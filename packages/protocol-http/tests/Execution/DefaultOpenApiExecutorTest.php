<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Observability\SpanInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\OpenApiPayload;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Execution\DefaultOpenApiExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationHandle;
use Alama\Arazzo\Sources\Resolver\Interfaces\SourceResolver;
use cebe\openapi\Reader;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Throwable;

function executorTestHostResolver(): HostResolver
{
    return new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    };
}

function executorUnsafeClientPolicy(): HttpPolicy
{
    return HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(
            TransferPolicy::default()->withAllowUnsafeClient(true),
        ),
    );
}

it('builds and sends an openapi request using the schema to route parameters', function () {
    $openapiJson = <<<'JSON'
    {
      "openapi": "3.0.0",
      "info": { "title": "API", "version": "1.0" },
      "servers": [{ "url": "https://api.example.com/v1" }],
      "paths": {
        "/users/{userId}": {
          "get": {
            "operationId": "getUser",
            "parameters": [
              { "name": "userId", "in": "path", "required": true, "schema": { "type": "integer" } },
              { "name": "limit", "in": "query", "schema": { "type": "integer" } },
              { "name": "X-Auth", "in": "header", "schema": { "type": "string" } }
            ]
          }
        }
      }
    }
    JSON;

    $openApi = Reader::readFromJson($openapiJson);

    $sourceDoc = new SourceDocument('test', SourceType::Openapi, 'http://test', json_decode($openapiJson, true));
    $sourceResolver = Mockery::mock(SourceResolver::class);
    $sourceResolver->shouldReceive('resolve')->andReturn($sourceDoc);

    $httpClient = Mockery::mock(ClientInterface::class);
    $httpClient->shouldReceive('sendRequest')->withArgs(function ($request) {
        expect($request->getMethod())->toBe('GET');
        expect((string) $request->getUri())->toBe('https://api.example.com/v1/users/42?limit=10');
        expect($request->getHeaderLine('X-Auth'))->toBe('token123');

        return true;
    })->andReturn(new Response(200));

    $requestFactory = Mockery::mock(RequestFactoryInterface::class);
    $requestFactory->shouldReceive('createRequest')->andReturnUsing(function ($method, $uri) {
        return new Request($method, $uri);
    });

    $executor = (new DefaultOpenApiExecutor(
        $httpClient,
        $requestFactory,
        new NullLogger(),
        policy: executorUnsafeClientPolicy(),
    ))->withHostResolver(executorTestHostResolver());

    $payload = new OpenApiPayload(
        auto: ['userId' => '42', 'limit' => '10', 'X-Auth' => 'token123'],
    );

    $source = new SourceDescription('test', 'test.json', SourceType::Openapi);
    $normalized = new NormalizedOpenApiOperation(
        path: '/users/{userId}',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com/v1',
        pathParameters: [
            'userId' => ['name' => 'userId', 'in' => 'path', 'schema' => ['type' => 'integer']],
        ],
        queryParameters: [
            'limit' => ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
        ],
        headerParameters: [
            'X-Auth' => ['name' => 'X-Auth', 'in' => 'header', 'schema' => ['type' => 'string']],
        ],
    );

    $resolved = new OpenApiOperationHandle(
        new ResolvedOperation(
            source: $source,
            normalized: $normalized,
            rpcProtocol: null,
            operationName: null,
            rpcMethod: null,
            graphqlOperation: null,
            interaction: null,
        ),
        $openApi,
        clone $openApi->paths->getPath('/users/{userId}')->get,
    );

    $response = $executor->execute($resolved, $payload, timeoutSeconds: 5.0);

    expect($response->getStatusCode())->toBe(200);
});

it('logs and falls back to the raw value when a parameter cannot be cast to its schema type', function () {
    $openapiJson = <<<'JSON'
    {
      "openapi": "3.0.0",
      "info": { "title": "API", "version": "1.0" },
      "servers": [{ "url": "https://api.example.com/v1" }],
      "paths": {
        "/search": {
          "get": {
            "operationId": "search",
            "parameters": [
              { "name": "limit", "in": "query", "schema": { "type": "integer" } }
            ]
          }
        }
      }
    }
    JSON;

    $openApi = Reader::readFromJson($openapiJson);

    $httpClient = Mockery::mock(ClientInterface::class);
    $httpClient->shouldReceive('sendRequest')->withArgs(function ($request) {
        // The uncastable value is forwarded as-is rather than dropped.
        expect((string) $request->getUri())->toBe('https://api.example.com/v1/search?limit=not-a-number');

        return true;
    })->andReturn(new Response(200));

    $requestFactory = Mockery::mock(RequestFactoryInterface::class);
    $requestFactory->shouldReceive('createRequest')->andReturnUsing(function ($method, $uri) {
        return new Request($method, $uri);
    });

    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('warning')->once()->with(Mockery::pattern("/^Failed to cast value to schema type 'integer'/"));
    $logger->shouldReceive('debug')->zeroOrMoreTimes();
    $executor = (new DefaultOpenApiExecutor($httpClient, $requestFactory, $logger, policy: executorUnsafeClientPolicy()))->withHostResolver(executorTestHostResolver());

    $payload = new OpenApiPayload(auto: ['limit' => 'not-a-number']);

    $source = new SourceDescription('test', 'test.json', SourceType::Openapi);
    $normalized = new NormalizedOpenApiOperation(
        path: '/search',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com/v1',
        queryParameters: [
            'limit' => ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
        ],
    );

    $resolved = new OpenApiOperationHandle(
        new ResolvedOperation(
            source: $source,
            normalized: $normalized,
            rpcProtocol: null,
            operationName: null,
            rpcMethod: null,
            graphqlOperation: null,
            interaction: null,
        ),
        $openApi,
        clone $openApi->paths->getPath('/search')->get,
    );

    expect($executor->execute($resolved, $payload, timeoutSeconds: 5.0)->getStatusCode())->toBe(200);
});

it('compiles an indexed expression into the request path', function () {
    $openapiJson = <<<'JSON'
    {
      "openapi": "3.0.0",
      "info": { "title": "API", "version": "1.0" },
      "servers": [{ "url": "https://api.example.com" }],
      "paths": {
        "/v3/pet/{petId}": {
          "get": {
            "operationId": "getPetById",
            "parameters": [
              { "name": "petId", "in": "path", "required": true, "schema": { "type": "integer" } }
            ]
          }
        }
      }
    }
    JSON;

    $openApi = Reader::readFromJson($openapiJson);

    $httpClient = Mockery::mock(ClientInterface::class);
    $httpClient->shouldReceive('sendRequest')->withArgs(function ($request) {
        expect($request->getMethod())->toBe('GET');
        expect((string) $request->getUri())->toBe('https://api.example.com/v3/pet/1');

        return true;
    })->andReturn(new Response(200));

    $requestFactory = Mockery::mock(RequestFactoryInterface::class);
    $requestFactory->shouldReceive('createRequest')->andReturnUsing(function ($method, $uri) {
        return new Request($method, $uri);
    });

    $executor = (new DefaultOpenApiExecutor($httpClient, $requestFactory, new NullLogger(), policy: executorUnsafeClientPolicy()))->withHostResolver(executorTestHostResolver());

    $payload = new OpenApiPayload(auto: ['petId' => '1']);

    $source = new SourceDescription('test', 'test.json', SourceType::Openapi);
    $normalized = new NormalizedOpenApiOperation(
        path: '/v3/pet/{petId}',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com',
        pathParameters: [
            'petId' => ['name' => 'petId', 'in' => 'path', 'schema' => ['type' => 'integer']],
        ],
    );

    $resolved = new OpenApiOperationHandle(
        new ResolvedOperation(
            source: $source,
            normalized: $normalized,
            rpcProtocol: null,
            operationName: null,
            rpcMethod: null,
            graphqlOperation: null,
            interaction: null,
        ),
        $openApi,
        clone $openApi->paths->getPath('/v3/pet/{petId}')->get,
    );

    expect($executor->execute($resolved, $payload, timeoutSeconds: 5.0)->getStatusCode())->toBe(200);
});

it('handles cookies, request body, scalar/form body, schema casting types, and Guzzle per-request timeout', function () {
    $openapiJson = <<<'JSON'
    {
      "openapi": "3.0.0",
      "info": { "title": "API", "version": "1.0" },
      "servers": [{ "url": "https://api.example.com" }],
      "paths": {
        "/items": {
          "post": {
            "operationId": "createItem",
            "parameters": [
              { "name": "sid", "in": "cookie", "schema": { "type": "string" } },
              { "name": "ratio", "in": "query", "schema": { "type": "number" } },
              { "name": "active", "in": "query", "schema": { "type": "boolean" } },
              { "name": "tags", "in": "query", "schema": { "type": "array" } },
              { "name": "extra", "in": "query", "schema": { "type": "object" } }
            ]
          }
        }
      }
    }
    JSON;

    $openApi = Reader::readFromJson($openapiJson);
    $source = new SourceDescription('test', 'test.json', SourceType::Openapi);
    $normalized = new NormalizedOpenApiOperation(
        path: '/items',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
        queryParameters: [
            'ratio' => ['name' => 'ratio', 'in' => 'query', 'schema' => ['type' => 'number']],
            'active' => ['name' => 'active', 'in' => 'query', 'schema' => ['type' => 'boolean']],
            'tags' => ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array']],
            'extra' => ['name' => 'extra', 'in' => 'query', 'schema' => ['type' => 'object']],
        ],
        cookieParameters: [
            'sid' => ['name' => 'sid', 'in' => 'cookie', 'schema' => ['type' => 'string']],
        ],
    );

    $resolved = new OpenApiOperationHandle(
        new ResolvedOperation($source, $normalized, null, null, null, null, null),
        $openApi,
        clone $openApi->paths->getPath('/items')->post,
    );

    $capturedOptions = null;
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->once()->withArgs(function ($method, $uri, $options) use (&$capturedOptions) {
        $capturedOptions = ['method' => $method, 'uri' => $uri, 'options' => $options];

        return true;
    })->andReturn(new Response(201));

    $executor = (new DefaultOpenApiExecutor($guzzle, new HttpFactory()))->withHostResolver(executorTestHostResolver());

    $payload = new OpenApiPayload(
        auto: ['sid' => 'abc', 'ratio' => '1.5', 'active' => 'true', 'tags' => ['a'], 'extra' => 'raw', 'untyped' => 'keep'],
        body: ['name' => 'widget'],
        bodyMediaType: 'application/json',
    );

    $response = $executor->execute($resolved, $payload, timeoutSeconds: 3.5);

    expect($response->getStatusCode())->toBe(201)
        ->and($capturedOptions['method'])->toBe('POST')
        ->and($capturedOptions['options']['timeout'])->toBe(3.5)
        ->and($capturedOptions['options']['body'])->toBe('{"name":"widget"}')
        ->and($capturedOptions['options']['headers']['Cookie'])->toBe(['sid=abc']);

    // Non-JSON form body path via PSR-18 client
    $capturedFormBody = null;
    $psr18 = Mockery::mock(ClientInterface::class);
    $psr18->shouldReceive('sendRequest')->once()->withArgs(function ($req) use (&$capturedFormBody) {
        $capturedFormBody = (string) $req->getBody();

        return true;
    })->andReturn(new Response(200));

    $formExecutor = (new DefaultOpenApiExecutor($psr18, new HttpFactory(), policy: executorUnsafeClientPolicy()))->withHostResolver(executorTestHostResolver());
    $formExecutor->execute($resolved, new OpenApiPayload(body: ['a' => '1'], bodyMediaType: 'application/x-www-form-urlencoded'), timeoutSeconds: 5.0);

    expect($capturedFormBody)->toBe('a=1');
});

test('it_redacts_query_credentials_from_logs_and_traces', function (): void {
    $openapiJson = <<<'JSON'
    {
      "openapi": "3.0.3",
      "info": { "title": "Query Auth API", "version": "1.0" },
      "servers": [{ "url": "https://api.example.com/v1" }],
      "components": {
        "securitySchemes": {
          "query_key": { "type": "apiKey", "in": "query", "name": "api_key" },
          "custom_sig": { "type": "apiKey", "in": "query", "name": "auth_sig" }
        }
      },
      "paths": {
        "/items": {
          "get": {
            "operationId": "listItems",
            "security": [{ "query_key": [], "custom_sig": [] }],
            "parameters": [
              { "name": "limit", "in": "query", "schema": { "type": "integer" } }
            ]
          }
        }
      }
    }
    JSON;

    $openApi = Reader::readFromJson($openapiJson);
    $source = new SourceDescription('catalog', 'catalog.json', SourceType::Openapi);
    $normalized = new NormalizedOpenApiOperation(
        path: '/items',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com/v1',
        queryParameters: [
            'limit' => ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
        ],
    );
    $resolved = new OpenApiOperationHandle(
        new ResolvedOperation(source: $source, normalized: $normalized),
        $openApi,
        clone $openApi->paths->getPath('/items')->get,
    );

    $sourcePolicy = SourcePolicy::default()
        ->withCredential('query_key', Credential::apiKey('top-secret'))
        ->withCredential('custom_sig', Credential::apiKey('sig-secret-99'));

    $logs = [];
    $logger = new class($logs) extends AbstractLogger
    {
        /** @param list<array{level: mixed, message: string, context: array<mixed, mixed>}> $logs */
        public function __construct(public array &$logs) {}

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->logs[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }
    };

    $spans = [];
    $tracer = new class($spans) implements TracerInterface
    {
        /** @param list<array<string, mixed>> $spans */
        public function __construct(public array &$spans) {}

        public function startSpan(string $name, array $attributes = []): SpanInterface
        {
            $idx = count($this->spans);
            $this->spans[$idx] = [
                'name' => $name,
                'attributes' => $attributes,
                'events' => [],
                'statusDescription' => null,
            ];
            $ref = &$this->spans[$idx];

            return new class($ref) implements SpanInterface
            {
                /** @param array<string, mixed> $slot */
                public function __construct(private array &$slot) {}

                public function setAttribute(string $key, bool|float|int|string $value): void
                {
                    $this->slot['attributes'][$key] = $value;
                }

                public function addEvent(string $name, array $attributes = []): void
                {
                    $this->slot['events'][] = ['name' => $name, 'attributes' => $attributes];
                }

                public function recordException(Throwable $exception): void {}

                public function setStatus(bool $ok, ?string $description = null): void
                {
                    $this->slot['statusDescription'] = $description;
                }

                public function end(): void {}
            };
        }

        public function injectContext(array &$carrier): void {}

        public function extractContext(array $carrier): ?array
        {
            return null;
        }
    };

    // 1. Success path: wire request carries real query secrets; logs and OTel url.full redact them.
    $wireUrls = [];
    $client = Mockery::mock(ClientInterface::class);
    $client->shouldReceive('sendRequest')->once()->andReturnUsing(function (RequestInterface $request) use (&$wireUrls): Response {
        $wireUrls[] = (string) $request->getUri();

        return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
    });

    $executor = (new DefaultOpenApiExecutor($client, new HttpFactory(), $logger, $tracer, executorUnsafeClientPolicy()))
        ->withHostResolver(executorTestHostResolver());

    $response = $executor->execute($resolved, new OpenApiPayload(query: ['limit' => 10]), timeoutSeconds: 5.0, sourcePolicy: $sourcePolicy);

    expect($response->getStatusCode())->toBe(200)
        ->and($wireUrls[0])->toBe('https://api.example.com/v1/items?limit=10&api_key=top-secret&auth_sig=sig-secret-99');

    $serializedLogs = json_encode($logs, JSON_THROW_ON_ERROR);
    $serializedSpans = json_encode($spans, JSON_THROW_ON_ERROR);

    expect($spans[0]['attributes']['url.full'])->toBe('https://api.example.com/v1/items?limit=10&api_key=REDACTED&auth_sig=REDACTED')
        ->and($logs[0]['context']['url'])->toBe('https://api.example.com/v1/items?limit=10&api_key=REDACTED&auth_sig=REDACTED')
        ->and($serializedLogs)->not->toContain('top-secret')
        ->and($serializedLogs)->not->toContain('sig-secret-99')
        ->and($serializedSpans)->not->toContain('top-secret')
        ->and($serializedSpans)->not->toContain('sig-secret-99');

    // 2. Transport failure path: error logs and span status/attributes also redact query secrets.
    $logs = [];
    $spans = [];
    $failingClient = Mockery::mock(ClientInterface::class);
    $failingClient->shouldReceive('sendRequest')->once()->andReturnUsing(function (RequestInterface $request): never {
        throw new RuntimeException('Failed connecting to '.(string) $request->getUri());
    });

    $failingExecutor = (new DefaultOpenApiExecutor($failingClient, new HttpFactory(), $logger, $tracer, executorUnsafeClientPolicy()))
        ->withHostResolver(executorTestHostResolver());

    expect(fn () => $failingExecutor->execute($resolved, new OpenApiPayload(query: ['limit' => 10]), timeoutSeconds: 5.0, sourcePolicy: $sourcePolicy))
        ->toThrow(RuntimeException::class);

    $failLogs = json_encode($logs, JSON_THROW_ON_ERROR);
    $failSpans = json_encode($spans, JSON_THROW_ON_ERROR);

    expect($failLogs)->not->toContain('top-secret')
        ->and($failLogs)->not->toContain('sig-secret-99')
        ->and($failSpans)->not->toContain('top-secret')
        ->and($failSpans)->not->toContain('sig-secret-99');

    // 3. Policy violation failure path: HttpPolicyViolationException warning/event logs redact query secrets.
    $logs = [];
    $spans = [];
    $deniedPolicy = HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()
            ->withNetwork(NetworkPolicy::default()->withDeniedHosts(['api.example.com']))
            ->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
    );
    $deniedExecutor = (new DefaultOpenApiExecutor(Mockery::mock(ClientInterface::class), new HttpFactory(), $logger, $tracer, $deniedPolicy))
        ->withHostResolver(executorTestHostResolver());

    expect(fn () => $deniedExecutor->execute($resolved, new OpenApiPayload(query: ['limit' => 10]), timeoutSeconds: 5.0, sourcePolicy: $sourcePolicy))
        ->toThrow(HttpPolicyViolationException::class);

    $deniedLogs = json_encode($logs, JSON_THROW_ON_ERROR);
    $deniedSpans = json_encode($spans, JSON_THROW_ON_ERROR);

    expect($deniedLogs)->not->toContain('top-secret')
        ->and($deniedLogs)->not->toContain('sig-secret-99')
        ->and($deniedSpans)->not->toContain('top-secret')
        ->and($deniedSpans)->not->toContain('sig-secret-99');
});
