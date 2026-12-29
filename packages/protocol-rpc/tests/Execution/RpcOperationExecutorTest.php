<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Observability\NullSpan;
use Alama\Arazzo\Contracts\Observability\SpanInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcPolicyViolationException;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcFailureMapper;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcHostResolver;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcRequestBuilder;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\ProtobufOperationResolver;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransfer;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransferMapper;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;

class RpcExecutorMockEngine extends TestExpression
{
    public function evaluate(SpecExpression $expression, EvaluationContext $context): mixed
    {
        return $expression->raw;
    }
}

class RpcExecutorFakeResolver extends ProtobufOperationResolver
{
    public function __construct(private ResolvedOperation $resolved) {}

    public function supportsStep(Step $step, ArazzoDocument $document): bool
    {
        return true;
    }

    public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        return $this->resolved;
    }
}

class RpcExecutorFakeClient implements ClientInterface
{
    public ?RequestInterface $lastRequest = null;

    public bool $throwOnSend = false;

    public function __construct(private ResponseInterface $response) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if ($this->throwOnSend) {
            throw new RpcExecutorClientException('connection refused');
        }

        $this->lastRequest = $request;

        return $this->response;
    }
}

class RpcExecutorClientException extends RuntimeException implements ClientExceptionInterface {}

/**
 * @return list<array{name: string, type: string, number: int, repeated: bool}>
 */
function rpcExecutorResultFields(): array
{
    return [['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false]];
}

/**
 * @return list<array{name: string, type: string, number: int, repeated: bool}>
 */
function rpcExecutorAddFields(): array
{
    return [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'b', 'type' => 'int32', 'number' => 2, 'repeated' => false],
    ];
}

function rpcExecutorBody(int $result, bool $framed = true): string
{
    $codec = new RpcMessageCodec();
    $message = $codec->encodeBinary(rpcExecutorResultFields(), ['result' => $result]);

    return $framed ? $codec->frame($message) : $message;
}

function rpcExecutorDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf)],
        [],
        new Components([], [], [], []),
        [],
    );
}

function rpcExecutorResolvedOperation(
    RpcProtocol $protocol = RpcProtocol::Grpc,
    string $url = 'https://198.51.100.10:9090',
    bool $withResultFields = true,
): ResolvedOperation {
    return new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf),
        normalized: new NormalizedOpenApiOperation(
            path: 'CalculatorService/Add',
            method: 'POST',
            resolvedServerUrl: $url,
            requestBodies: ['application/protobuf' => [
                'requestFields' => rpcExecutorAddFields(),
                'responseFields' => $withResultFields ? rpcExecutorResultFields() : [],
            ]],
        ),
        rpcProtocol: $protocol,
    );
}

function rpcExecutor(ProtobufOperationResolver $resolver, ClientInterface $client): RpcOperationExecutor
{
    $psr17 = new HttpFactory();

    return (new RpcOperationExecutor(
        operationResolver: $resolver,
        requestBuilder: new RpcRequestBuilder(
            requestFactory: $psr17,
            streamFactory: $psr17,
            expression: new RpcExecutorMockEngine(),
            codec: new RpcMessageCodec(),
        ),
        httpClient: $client,
        responseMapper: new RpcResponseTransferMapper(new RpcMessageCodec()),
        failureMapper: new RpcFailureMapper(),
    ))->withSafetyPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true));
}

function rpcExecutorStep(array $parameters = []): Step
{
    return new Step('add', null, StepTarget::rpc('$sourceDescriptions.calculator.CalculatorService/Add', RpcProtocol::Grpc), new StepFlow(), new StepIo(parameters: $parameters));
}

function rpcExecutorContext(): WorkflowContext
{
    return new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');
}

it('exposes the rpc plugin contract', function (): void {
    $executor = rpcExecutor(
        new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()),
        new RpcExecutorFakeClient(new Response(200)),
    );

    expect($executor)->toBeInstanceOf(OperationExecutorPluginInterface::class);
    expect($executor->protocol())->toBe('rpc')
        ->and($executor->isFallback())->toBeFalse();
    expect($executor->supports(rpcExecutorStep(), rpcExecutorDocument()))->toBeTrue();
    expect($executor->supports(new Step('a', null, new StepTarget(action: 'send'), new StepFlow(), new StepIo()), rpcExecutorDocument()))->toBeFalse();
});

it('posts a framed grpc message and reports the decoded transfer on success', function (): void {
    $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '0', 'Content-Type' => 'application/grpc'], rpcExecutorBody(8)));
    $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()), $client);

    $outcome = $executor->execute(
        rpcExecutorStep([new Parameter('a', null, 5), new Parameter('b', null, 3)]),
        rpcExecutorContext(),
        rpcExecutorDocument(),
        'exec-1',
    );

    expect($client->lastRequest)->not->toBeNull();
    expect($client->lastRequest->getMethod())->toBe('POST');
    expect((string) $client->lastRequest->getUri())->toBe('https://198.51.100.10:9090/CalculatorService/Add');
    expect($client->lastRequest->getHeaderLine('Content-Type'))->toBe('application/grpc');

    $codec = new RpcMessageCodec();
    $framedRequest = (string) $client->lastRequest->getBody();
    expect($codec->unframe($framedRequest))->toBe($codec->encodeBinary(rpcExecutorAddFields(), ['a' => 5, 'b' => 3]));

    expect($outcome->suspended)->toBeFalse();
    expect($outcome->failureCategory)->toBeNull();
    expect($outcome->statusCode)->toBe(0);
    expect($outcome->responseBody['transfer'])->toBeInstanceOf(RpcResponseTransfer::class);
    expect($outcome->responseBody['transfer']->view('proto'))->toBe(['result' => 8]);
});

it('maps a twirp success to the HTTP status and a decoded proto view', function (): void {
    $client = new RpcExecutorFakeClient(new Response(200, ['Content-Type' => 'application/protobuf'], rpcExecutorBody(8, false)));
    $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation(RpcProtocol::Twirp)), $client);

    $outcome = $executor->execute(
        rpcExecutorStep([new Parameter('a', null, 5), new Parameter('b', null, 3)]),
        rpcExecutorContext(),
        rpcExecutorDocument(),
        'exec-1',
    );

    expect($client->lastRequest->getHeaderLine('Content-Type'))->toBe('application/protobuf');
    expect((string) $client->lastRequest->getBody())->toBe("\x08\x05\x10\x03");

    expect($outcome->statusCode)->toBe(200);
    expect($outcome->failureCategory)->toBeNull();
    expect($outcome->responseBody['transfer']->view('proto'))->toBe(['result' => 8]);
});

it('maps a grpc-status error into a failed rpc-error outcome', function (): void {
    $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '13', 'Grpc-Message' => 'invalid argument'], "\x00\x00\x00\x00\x00"));
    $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()), $client);

    $outcome = $executor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-1');

    expect($outcome->failureCategory)->toBe('rpc-error');
    expect($outcome->statusCode)->toBe(13);
    expect($outcome->responseBody['rpc.error'])->toBe(13);
    expect($outcome->responseBody['rpc.message'])->toBe('invalid argument');
    expect($outcome->responseBody['transfer'])->toBeInstanceOf(RpcResponseTransfer::class);
});

it('maps a non-2xx response without an RPC code into a transport failure', function (): void {
    $client = new RpcExecutorFakeClient(new Response(503, [], ''));
    $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()), $client);

    $outcome = $executor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-1');

    expect($outcome->failureCategory)->toBe('transport');
    expect($outcome->statusCode)->toBe(503);
});

it('maps a transport exception into a transport failure with the message in meta', function (): void {
    $client = new RpcExecutorFakeClient(new Response(200));
    $client->throwOnSend = true;
    $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()), $client);

    $outcome = $executor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-1');

    expect($outcome->isFailed())->toBeTrue()
        ->and($outcome->statusCode)->toBeNull()
        ->and($outcome->failureCategory)->toBe('transport')
        ->and($outcome->exception)->toBeInstanceOf(ClientExceptionInterface::class)
        ->and($outcome->responseBody['error'] ?? null)->toBe('connection refused');
});

it('applies SourcePolicy headers/timeout and emits Tier-2 logs and W3C traceparent spans', function (): void {
    $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '0', 'Content-Type' => 'application/grpc'], rpcExecutorBody(8)));

    $logs = [];
    $logger = new class($logs) extends AbstractLogger
    {
        /** @param list<string> $logs */
        public function __construct(public array &$logs) {}

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->logs[] = (string) $message;
        }
    };

    $spans = [];
    $tracer = new class($spans) implements TracerInterface
    {
        /** @param list<string> $spans */
        public function __construct(public array &$spans) {}

        public function startSpan(string $name, array $attributes = []): SpanInterface
        {
            $this->spans[] = $name;

            return new NullSpan();
        }

        public function injectContext(array &$carrier): void
        {
            $carrier['traceparent'] = '00-33333333333333333333333333333333-4444444444444444-01';
        }

        public function extractContext(array $carrier): ?array
        {
            return null;
        }
    };

    $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()), $client)
        ->withLogger($logger)
        ->withTracer($tracer);

    $context = rpcExecutorContext()->withActiveSourcePolicy(
        SourcePolicy::default()
            ->withHeader('X-Rpc-Tenant', 'beta')
            ->withHeader('Content-Type', 'should-not-override')
            ->withTimeoutSeconds(4.0),
    );

    $outcome = $executor->execute(rpcExecutorStep([new Parameter('a', null, 5), new Parameter('b', null, 3)]), $context, rpcExecutorDocument(), 'exec-1');

    expect($outcome->statusCode)->toBe(0)
        ->and($client->lastRequest->getHeaderLine('X-Rpc-Tenant'))->toBe('beta')
        ->and($client->lastRequest->getHeaderLine('Content-Type'))->toBe('application/grpc')
        ->and($client->lastRequest->getHeaderLine('traceparent'))->toBe('00-33333333333333333333333333333333-4444444444444444-01')
        ->and($spans)->toBe(['arazzo.rpc.request'])
        ->and($logs)->toContain('Executed RPC operation.');
});

it('throws ExecutionException when RPC resolution fails or rpcProtocol is missing on execute and preflight', function (): void {
    $failingResolver = new class() extends ProtobufOperationResolver
    {
        public function __construct() {}

        public function supportsStep(Step $step, ArazzoDocument $document): bool
        {
            return true;
        }

        public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
        {
            throw new RuntimeException('proto missing');
        }
    };

    $executor = rpcExecutor($failingResolver, new RpcExecutorFakeClient(new Response(200)));
    expect(fn () => $executor->preflight(rpcExecutorStep(), rpcExecutorDocument()))
        ->toThrow(ExecutionException::class, 'RPC resolution failed');
    expect(fn () => $executor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-1'))
        ->toThrow(ExecutionException::class, 'RPC resolution failed');

    $nullProtocolOp = new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf),
        normalized: new NormalizedOpenApiOperation(
            path: '/calculator.CalculatorService/Add',
            method: 'post',
            resolvedServerUrl: 'https://198.51.100.10:9090',
            requestBodies: ['application/protobuf' => ['requestFields' => [], 'responseFields' => []]],
        ),
        rpcProtocol: null,
    );
    $nullProtoExecutor = (new RpcOperationExecutor(
        operationResolver: new RpcExecutorFakeResolver($nullProtocolOp),
        requestBuilder: new class(new HttpFactory(), new HttpFactory(), new RpcExecutorMockEngine(), new RpcMessageCodec()) extends RpcRequestBuilder
        {
            public function build(Step $step, WorkflowContext $context, ArazzoDocument $document, ResolvedOperation $resolved): RequestInterface
            {
                return (new HttpFactory())->createRequest('POST', 'https://198.51.100.10:9090');
            }
        },
        httpClient: new RpcExecutorFakeClient(new Response(200)),
        responseMapper: new RpcResponseTransferMapper(new RpcMessageCodec()),
        failureMapper: new RpcFailureMapper(),
    ))->withSafetyPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true));

    expect(fn () => $nullProtoExecutor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-1'))
        ->toThrow(ExecutionException::class, 'does not declare an rpcProtocol');
});

test('it_blocks_ssrf_rpc_endpoints', function (): void {
    $blockedUrls = [
        'http://169.254.169.254/demo.Svc/Call',
        'http://localhost:9090/demo.Svc/Call',
        'http://LOCALHOST./demo.Svc/Call',
        'http://sub.localhost/demo.Svc/Call',
        'http://127.0.0.1:9090/demo.Svc/Call',
        'http://10.0.0.1/demo.Svc/Call',
        'http://172.16.0.1/demo.Svc/Call',
        'http://192.168.1.1/demo.Svc/Call',
        'http://100.64.0.1/demo.Svc/Call',
        'http://0.0.0.0/demo.Svc/Call',
        'http://[::1]:9090/demo.Svc/Call',
        'http://[::]/demo.Svc/Call',
        'http://[fe80::1]/demo.Svc/Call',
        'http://[fc00::1]/demo.Svc/Call',
        'http://[::ffff:169.254.169.254]/demo.Svc/Call',
        'http://[::127.0.0.1]/demo.Svc/Call',
        'http://[64:ff9b::169.254.169.254]/demo.Svc/Call',
        'http://[64:ff9b:1::10.0.0.1]/demo.Svc/Call',
        'http://[::ffff:0:127.0.0.1]/demo.Svc/Call',
        'http://[2002:a9fe:a9fe::1]/demo.Svc/Call',
        'http://2130706433/demo.Svc/Call',
        'http://0177.0.0.1/demo.Svc/Call',
        'http://0x7f000001/demo.Svc/Call',
        'http://127.1/demo.Svc/Call',
        'http://169.254.43518/demo.Svc/Call',
        'file:///etc/passwd',
        'ftp://rpc.example.com/demo.Svc/Call',
        'gopher://rpc.example.com/demo.Svc/Call',
        'mem://calculator.proto',
        '/local/path/calculator.proto',
    ];

    foreach ($blockedUrls as $blockedUrl) {
        $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '0'], rpcExecutorBody(1)));
        $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation(url: $blockedUrl)), $client);

        expect(fn () => $executor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-ssrf'))
            ->toThrow(RpcPolicyViolationException::class, null, "Expected SSRF target '{$blockedUrl}' to be rejected")
            ->and($client->lastRequest)->toBeNull();
    }
});

it('blocks hostnames resolving via DNS or OS hosts to private or link-local IPs before sendRequest', function (): void {
    $resolver = new class() extends RpcHostResolver
    {
        protected function queryDnsRecords(string $host): array|false
        {
            return [['ip' => '169.254.169.254']];
        }

        protected function queryOsHosts(string $host): array|false
        {
            return false;
        }
    };

    $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '0'], rpcExecutorBody(1)));
    $executor = rpcExecutor(
        new RpcExecutorFakeResolver(rpcExecutorResolvedOperation(url: 'https://rebind.example/demo.Svc/Call')),
        $client,
    )->withSafetyGuard(new RpcOutboundSafetyGuard(hostResolver: $resolver));

    expect(fn () => $executor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-rebind'))
        ->toThrow(RpcPolicyViolationException::class, '169.254.169.254')
        ->and($client->lastRequest)->toBeNull();
});

it('allows localhost and private endpoints when explicitly opted in via RpcOutboundSafetyPolicy', function (): void {
    $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '0', 'Content-Type' => 'application/grpc'], rpcExecutorBody(42)));
    $localPolicy = RpcOutboundSafetyPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true);

    $executor = rpcExecutor(
        new RpcExecutorFakeResolver(rpcExecutorResolvedOperation(url: 'http://localhost:9090/CalculatorService/Add')),
        $client,
    )->withSafetyPolicy($localPolicy);

    $outcome = $executor->execute(rpcExecutorStep(), rpcExecutorContext(), rpcExecutorDocument(), 'exec-local');

    expect($outcome->isFailed())->toBeFalse()
        ->and($client->lastRequest)->not->toBeNull()
        ->and((string) $client->lastRequest->getUri())->toBe('http://localhost:9090/CalculatorService/Add');
});

test('it_wires_outputs_payload_and_source_policy_credentials', function (): void {
    $publicResolver = new class() extends RpcHostResolver
    {
        protected function queryDnsRecords(string $host): array|false
        {
            return [['ip' => '198.51.100.10']];
        }

        protected function queryOsHosts(string $host): array|false
        {
            return false;
        }
    };

    $client = new RpcExecutorFakeClient(new Response(
        200,
        ['Grpc-Status' => '0', 'Content-Type' => 'application/grpc', 'X-Request-Id' => 'req-99'],
        rpcExecutorBody(42),
    ));

    $resolved = new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf),
        normalized: new NormalizedOpenApiOperation(
            path: 'demo.calculator.CalculatorService/Add',
            method: 'POST',
            resolvedServerUrl: 'https://fallback.example',
            requestBodies: ['application/protobuf' => [
                'package' => 'demo.calculator',
                'service' => 'CalculatorService',
                'method' => 'Add',
                'requestFields' => rpcExecutorAddFields(),
                'responseFields' => rpcExecutorResultFields(),
            ]],
        ),
        rpcProtocol: RpcProtocol::Grpc,
        rpcMethod: 'demo.calculator.CalculatorService/Add',
    );

    $psr17 = new HttpFactory();
    $executor = (new RpcOperationExecutor(
        operationResolver: new RpcExecutorFakeResolver($resolved),
        requestBuilder: new RpcRequestBuilder(
            requestFactory: $psr17,
            streamFactory: $psr17,
            expression: Expression::make(),
            codec: new RpcMessageCodec(),
        ),
        httpClient: $client,
        responseMapper: new RpcResponseTransferMapper(new RpcMessageCodec()),
        failureMapper: new RpcFailureMapper(),
    ))->withSafetyGuard(new RpcOutboundSafetyGuard(
        RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true),
        $publicResolver,
    ));

    $step = new Step(
        'addStep',
        null,
        StepTarget::rpc('$sourceDescriptions.calculator.demo.calculator.CalculatorService/Add', RpcProtocol::Grpc),
        new StepFlow(),
        new StepIo(
            requestBody: new RequestBody(
                contentType: 'application/grpc',
                payload: ['a' => 12, 'b' => 1],
                replacements: [new PayloadReplacement('/b', '$inputs.second')],
            ),
            outputs: [
                'sum' => new SpecExpression('$response.body#/result'),
                'sumSelector' => new Selector('$response.body', '$.result', ExpressionType::JsonPath),
                'sumJsonPath' => new SpecExpression('$.result'),
                'requestId' => new SpecExpression('$response.header.x-request-id'),
                'label' => 'computed',
            ],
        ),
    );

    $context = (new WorkflowContext('def_1', inputs: ['second' => 30], workflowId: 'wf_1', executionId: 'exec_1'))
        ->withActiveSourcePolicy(
            SourcePolicy::default()
                ->withServer('https://rpc.example')
                ->withHeader('X-Rpc-Tenant', 'acme')
                ->withCredential('bearerAuth', Credential::bearer('secret-rpc-token')),
        );

    $outcome = $executor->execute($step, $context, rpcExecutorDocument(), 'exec-1');

    expect($client->lastRequest)->not->toBeNull()
        ->and((string) $client->lastRequest->getUri())->toBe('https://rpc.example/demo.calculator.CalculatorService/Add')
        ->and($client->lastRequest->getHeaderLine('Authorization'))->toBe('Bearer secret-rpc-token')
        ->and($client->lastRequest->getHeaderLine('X-Rpc-Tenant'))->toBe('acme');

    $codec = new RpcMessageCodec();
    $unframed = $codec->unframe((string) $client->lastRequest->getBody());
    expect($unframed)->not->toBeNull()
        ->and($codec->decodeBinary(rpcExecutorAddFields(), $unframed))->toBe(['a' => 12, 'b' => 30]);

    expect($outcome->isFailed())->toBeFalse()
        ->and($outcome->outputs)->toBe([
            'sum' => 42,
            'sumSelector' => 42,
            'sumJsonPath' => 42,
            'requestId' => 'req-99',
            'label' => 'computed',
        ]);
});

it('applies basic, oauth2, and apiKey SourcePolicy credentials without clobbering explicit step metadata headers', function (): void {
    $publicResolver = new class() extends RpcHostResolver
    {
        protected function queryDnsRecords(string $host): array|false
        {
            return [['ip' => '198.51.100.10']];
        }

        protected function queryOsHosts(string $host): array|false
        {
            return false;
        }
    };

    $cases = [
        'basic' => [
            SourcePolicy::default()->withServer('https://rpc.example')->withCredential('basicAuth', Credential::basic('alice', 's3cr3t')),
            'Authorization',
            'Basic '.base64_encode('alice:s3cr3t'),
        ],
        'oauth2' => [
            SourcePolicy::default()->withServer('https://rpc.example')->withCredential('oauth', Credential::oauth2('tok-9', 'DPoP')),
            'Authorization',
            'DPoP tok-9',
        ],
        'apiKey' => [
            SourcePolicy::default()->withServer('https://rpc.example')->withCredential('X-Api-Key', Credential::apiKey('key-123')),
            'X-Api-Key',
            'key-123',
        ],
    ];

    foreach ($cases as [$policy, $header, $expectedValue]) {
        $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '0'], rpcExecutorBody(1)));
        $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()), $client)
            ->withSafetyGuard(new RpcOutboundSafetyGuard(
                RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true),
                $publicResolver,
            ));

        $executor->execute(
            rpcExecutorStep(),
            rpcExecutorContext()->withActiveSourcePolicy($policy),
            rpcExecutorDocument(),
            'exec-cred',
        );

        expect($client->lastRequest?->getHeaderLine($header))->toBe($expectedValue);
    }

    // Explicit step metadata Authorization header is preserved over SourcePolicy bearer credential.
    $client = new RpcExecutorFakeClient(new Response(200, ['Grpc-Status' => '0'], rpcExecutorBody(1)));
    $executor = rpcExecutor(new RpcExecutorFakeResolver(rpcExecutorResolvedOperation()), $client)
        ->withSafetyGuard(new RpcOutboundSafetyGuard(
            RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true),
            $publicResolver,
        ));

    $executor->execute(
        rpcExecutorStep([new Parameter('Authorization', ParameterIn::Metadata, 'Bearer step-override')]),
        rpcExecutorContext()->withActiveSourcePolicy(
            SourcePolicy::default()->withServer('https://rpc.example')->withCredential('bearerAuth', Credential::bearer('policy-token')),
        ),
        rpcExecutorDocument(),
        'exec-override',
    );

    expect($client->lastRequest?->getHeaderLine('Authorization'))->toBe('Bearer step-override');
});
