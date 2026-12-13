<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Http\Execution\AsyncApiStepExecutor;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\IdempotencyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RateLimitPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RedirectPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\AsyncApiOperationResolver;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class HttpIntegrationClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $bodies = [];

    /**
     * @param  list<ResponseInterface>  $responses
     */
    public function __construct(private array $responses = []) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $this->bodies[] = (string) $request->getBody();

        return array_shift($this->responses) ?? new Response(200, ['Content-Type' => 'application/json'], '{}');
    }
}

function httpIntegrationOpenApiSource(): SourceDocument
{
    return new SourceDocument(
        name: 'shop',
        type: SourceType::Openapi,
        canonicalUri: 'https://shop.test/openapi.json',
        content: [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Shop API', 'version' => '1.0.0'],
            'servers' => [['url' => 'https://198.51.100.20/v1']],
            'paths' => [
                '/tenants/{tenantId}/orders' => [
                    'post' => [
                        'operationId' => 'createOrder',
                        'parameters' => [
                            ['name' => 'tenantId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                            ['name' => 'dryRun', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                            ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                            ['name' => 'session', 'in' => 'cookie', 'schema' => ['type' => 'string']],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['sku', 'qty'],
                                        'properties' => [
                                            'sku' => ['type' => 'string'],
                                            'qty' => ['type' => 'integer'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => [
                                'description' => 'Created',
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            'type' => 'object',
                                            'required' => ['orderId', 'total'],
                                            'properties' => [
                                                'orderId' => ['type' => 'string'],
                                                'total' => ['type' => 'integer'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/ping' => [
                    'get' => [
                        'operationId' => 'ping',
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
        ],
    );
}

it('executes OpenAPI schema-driven parameter placement, idempotency injection, and strict vs non-strict response schema validation', function (): void {
    $arazzoDoc = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.1.0"
        info: { title: Shop Flow, version: "1.0" }
        sourceDescriptions:
          - { name: shop, url: https://shop.test/openapi.json, type: openapi }
        workflows:
          - workflowId: placeOrder
            steps:
              - stepId: create
                operationId: "$sourceDescriptions.shop.createOrder"
                parameters:
                  - { name: tenantId, in: path, value: "$inputs.tenant" }
                  - { name: dryRun, in: query, value: "false" }
                  - { name: X-Trace, in: header, value: "tr-{$inputs.tenant}" }
                  - { name: session, in: cookie, value: "sess-99" }
                requestBody:
                  contentType: application/json
                  payload:
                    sku: "INIT"
                    qty: 0
                  replacements:
                    - { target: /sku, value: "$inputs.sku" }
                    - { target: /qty, value: "$inputs.qty" }
                successCriteria:
                  - { condition: "$statusCode == 201" }
                outputs:
                  orderId: "$response.body#/orderId"
        YAML);

    $step = $arazzoDoc->firstWorkflow()->firstStep();
    $context = (new WorkflowContext(
        definitionId: 'def-shop',
        inputs: ['tenant' => 'acme', 'sku' => 'WIDGET-1', 'qty' => 3],
        workflowId: 'placeOrder',
        executionId: 'exec-shop-1',
    ))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0));

    // 1. Valid response passes strict validation and injects idempotency key.
    $client = new HttpIntegrationClient([
        new Response(201, ['Content-Type' => 'application/json'], '{"orderId":"ord-101","total":300}'),
        // Second call returns invalid response schema (total is string instead of integer).
        new Response(201, ['Content-Type' => 'application/json'], '{"orderId":"ord-102","total":"bad"}'),
        new Response(201, ['Content-Type' => 'application/json'], '{"orderId":"ord-103","total":"bad"}'),
    ]);
    $factory = new HttpFactory();
    $sources = Sources::make()->withDocument(httpIntegrationOpenApiSource());

    $unsafeTransfer = TransferPolicy::default()->withAllowUnsafeClient(true);
    $unsafeSafety = OutboundSafetyPolicy::default()->withTransfer($unsafeTransfer);

    $strictExecutor = HttpProtocol::make($client, $factory, $sources)
        ->withPolicy(HttpPolicy::default()->withIdempotency(IdempotencyPolicy::enabled('Idempotency-Key'))->withSafety($unsafeSafety))
        ->executor(strictValidation: true);

    $strictExecutor->preflight($step, $arazzoDoc);
    $okOutcome = $strictExecutor->execute($step, $context, $arazzoDoc, 'exec-shop-1');

    expect($okOutcome->isFailed())->toBeFalse()
        ->and($okOutcome->statusCode)->toBe(201)
        ->and($okOutcome->responseBody)->toBe(['orderId' => 'ord-101', 'total' => 300])
        ->and((string) $client->requests[0]->getUri())->toBe('https://198.51.100.20/v1/tenants/acme/orders?dryRun=false')
        ->and($client->requests[0]->getHeaderLine('X-Trace'))->toBe('tr-acme')
        ->and($client->requests[0]->getHeaderLine('Cookie'))->toContain('session=sess-99')
        ->and($client->requests[0]->hasHeader('Idempotency-Key'))->toBeTrue()
        ->and(json_decode($client->bodies[0], true))->toBe(['sku' => 'WIDGET-1', 'qty' => 3]);

    // 2. Strict mode rejects response violating the OpenAPI response schema with SchemaValidationException.
    expect(fn () => $strictExecutor->execute($step, $context, $arazzoDoc, 'exec-shop-2'))
        ->toThrow(SchemaValidationException::class);

    // 3. Non-strict mode tolerates response schema violation.
    $lenientExecutor = HttpProtocol::make($client, $factory, $sources)
        ->withPolicy(HttpPolicy::default()->withSafety($unsafeSafety))
        ->executor(strictValidation: false);
    $lenientOk = $lenientExecutor->execute($step, $context, $arazzoDoc, 'exec-shop-3');
    expect($lenientOk->isFailed())->toBeFalse()
        ->and($lenientOk->statusCode)->toBe(201);
});

it('enforces outbound safety chain: cross-origin credential stripping, redirect downgrade refusal, SSRF blocking, body cap, and fail-fast rate limiting', function (): void {
    $doc = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.1.0"
        info: { title: Safety Flow, version: "1.0" }
        sourceDescriptions:
          - { name: shop, url: https://shop.test/openapi.json, type: openapi }
        workflows:
          - workflowId: pingFlow
            steps:
              - stepId: ping
                operationId: "$sourceDescriptions.shop.ping"
                parameters:
                  - { name: Authorization, in: header, value: "Bearer secret-token" }
        YAML);
    $step = $doc->firstWorkflow()->firstStep();
    $ctx = (new WorkflowContext('def-safe', [], [], [], 'pingFlow', 'exec-safe-1'))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0));
    $sources = Sources::make()->withDocument(httpIntegrationOpenApiSource());
    $factory = new HttpFactory();

    $unsafeTransfer = TransferPolicy::default()->withAllowUnsafeClient(true);
    $unsafeSafety = OutboundSafetyPolicy::default()->withTransfer($unsafeTransfer);

    // 1. Cross-origin redirect strips Authorization header on hopped request.
    $redirectClient = new HttpIntegrationClient([
        new Response(302, ['Location' => 'https://203.0.113.20/final']),
        new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
    ]);
    $redirectExec = HttpProtocol::make($redirectClient, $factory, $sources)
        ->withPolicy(HttpPolicy::default()->withStrictValidation(false)->withSafety($unsafeSafety))
        ->executor();
    $redirectOutcome = $redirectExec->execute($step, $ctx, $doc, 'exec-redir');
    expect($redirectOutcome->isFailed())->toBeFalse()
        ->and($redirectOutcome->statusCode)->toBe(200)
        ->and($redirectClient->requests)->toHaveCount(2)
        ->and($redirectClient->requests[0]->getHeaderLine('Authorization'))->toBe('Bearer secret-token')
        ->and($redirectClient->requests[1]->hasHeader('Authorization'))->toBeFalse();

    // 2. HTTPS -> HTTP downgrade redirect is refused.
    $downgradeClient = new HttpIntegrationClient([
        new Response(302, ['Location' => 'http://198.51.100.20/insecure']),
    ]);
    $downgradeExec = HttpProtocol::make($downgradeClient, $factory, $sources)
        ->withPolicy(HttpPolicy::default()->withSafety(
            $unsafeSafety->withRedirects(new RedirectPolicy(maxRedirects: 5, allowDowngrade: false)),
        ))
        ->executor();
    $downgradeOutcome = $downgradeExec->execute($step, $ctx, $doc, 'exec-down');
    expect($downgradeOutcome->isFailed())->toBeTrue()
        ->and($downgradeClient->requests)->toHaveCount(1);

    // 3. SSRF NetworkPolicy denies 198.51.100.20 when placed in deniedHosts with zero outbound requests.
    $ssrfClient = new HttpIntegrationClient();
    $ssrfExec = HttpProtocol::make($ssrfClient, $factory, $sources)
        ->withPolicy(HttpPolicy::default()->withSafety(
            $unsafeSafety->withNetwork(new NetworkPolicy(deniedHosts: ['198.51.100.20'])),
        ))
        ->executor();
    $ssrfOutcome = $ssrfExec->execute($step, $ctx, $doc, 'exec-ssrf');
    expect($ssrfOutcome->isFailed())->toBeTrue()
        ->and($ssrfClient->requests)->toBeEmpty();

    // 4. TransferPolicy response byte cap rejects oversized response bodies.
    $bigClient = new HttpIntegrationClient([
        new Response(200, ['Content-Type' => 'application/json'], '{"payload":"'.str_repeat('a', 200).'"}'),
    ]);
    $capExec = HttpProtocol::make($bigClient, $factory, $sources)
        ->withPolicy(HttpPolicy::default()->withStrictValidation(false)->withSafety(
            OutboundSafetyPolicy::default()->withTransfer(new TransferPolicy(maxResponseBytes: 32, allowUnsafeClient: true)),
        ))
        ->executor();
    $capOutcome = $capExec->execute($step, $ctx, $doc, 'exec-cap');
    expect($capOutcome->isFailed())->toBeTrue();

    // 5. Fail-fast rate limiter rejects immediate second request when burst=1 and rate is tiny.
    $rlClient = new HttpIntegrationClient([
        new Response(200, ['Content-Type' => 'application/json'], '{}'),
        new Response(200, ['Content-Type' => 'application/json'], '{}'),
    ]);
    $rlExec = HttpProtocol::make($rlClient, $factory, $sources)
        ->withPolicy(HttpPolicy::default()->withStrictValidation(false)->withSafety($unsafeSafety)->withRateLimit(
            new RateLimitPolicy(requestsPerSecond: 0.01, burst: 1, failFast: true),
        ))
        ->executor();
    $first = $rlExec->execute($step, $ctx, $doc, 'exec-rl-1');
    $second = $rlExec->execute($step, $ctx, $doc, 'exec-rl-2');
    expect($first->isFailed())->toBeFalse()
        ->and($second->isFailed())->toBeTrue()
        ->and($rlClient->requests)->toHaveCount(1);
});

it('resolves AsyncAPI 3.0 channels, validates preflight, and executes send and receive steps end-to-end', function (): void {
    $asyncSource = new SourceDocument(
        name: 'broker',
        type: SourceType::Asyncapi,
        canonicalUri: 'https://broker.test/asyncapi.json',
        content: [
            'asyncapi' => '3.0.0',
            'info' => ['title' => 'Orders Broker', 'version' => '1.0'],
            'servers' => [
                'prod' => ['host' => 'events.shop.test', 'pathname' => '/v2', 'protocol' => 'https'],
            ],
            'channels' => [
                'orderEvents' => ['address' => 'orders/created'],
                'approvalCallbacks' => ['address' => 'orders/approved'],
            ],
            'operations' => [
                'publishOrder' => ['action' => 'send', 'channel' => ['$ref' => '#/channels/orderEvents']],
                'awaitApproval' => ['action' => 'receive', 'channel' => ['$ref' => '#/channels/approvalCallbacks']],
            ],
        ],
    );

    $doc = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.1.0"
        info: { title: Async Flow, version: "1.0" }
        sourceDescriptions:
          - { name: broker, url: https://broker.test/asyncapi.json, type: asyncapi }
        workflows:
          - workflowId: asyncFlow
            steps:
              - stepId: emitOrder
                action: send
                channelPath: "$sourceDescriptions.broker#/channels/orderEvents"
                requestBody:
                  contentType: application/json
                  payload: { orderId: "ord-1" }
              - stepId: waitApproval
                action: receive
                channelPath: "$sourceDescriptions.broker#/channels/approvalCallbacks"
                correlationId: "$inputs.corr"
              - stepId: badChannel
                action: send
                channelPath: "$sourceDescriptions.broker#/channels/doesNotExist"
        YAML);

    $steps = $doc->firstWorkflow()->steps->all();
    $client = new HttpIntegrationClient([new Response(202, ['Content-Type' => 'application/json'], '{"queued":true}')]);
    $factory = new HttpFactory();
    $sources = Sources::make()->withDocument($asyncSource);
    $resolver = AsyncApiOperationResolver::make($sources);

    $correlations = new class() implements PendingCorrelationRegistryInterface
    {
        /** @var list<array{id: string, channel: string}> */
        public array $recorded = [];

        public function create(string $correlationId, string $executionId, string $stepId, string $channelPath, ?int $timeoutSeconds = null): void
        {
            $this->recorded[] = ['id' => $correlationId, 'channel' => $channelPath];
        }

        public function findByCorrelationId(string $correlationId): ?PendingCorrelation
        {
            return null;
        }

        public function consume(string $correlationId): void {}

        public function existsForExecution(string $executionId): bool
        {
            return false;
        }
    };

    $executor = (new AsyncApiStepExecutor(
        $correlations,
        Expression::make(),
        $client,
        $factory,
        $factory,
        $factory,
        $resolver,
    ))->withPolicy(
        HttpPolicy::default()->withSafety(
            OutboundSafetyPolicy::default()->withTransfer(
                TransferPolicy::default()->withAllowUnsafeClient(true),
            ),
        ),
    );

    // Preflight passes for known channels and throws for missing channel.
    $executor->preflight($steps[0], $doc);
    $executor->preflight($steps[1], $doc);
    expect(fn () => $executor->preflight($steps[2], $doc))->toThrow(Exception::class);

    $ctx = new WorkflowContext('def-async', ['corr' => 'corr-777'], [], [], 'asyncFlow', 'exec-async-1');
    $sendOutcome = $executor->execute($steps[0], $ctx, $doc, 'exec-async-1');
    $recvOutcome = $executor->execute($steps[1], $ctx, $doc, 'exec-async-1');

    expect($sendOutcome->statusCode)->toBe(202)
        ->and((string) $client->requests[0]->getUri())->toBe('https://events.shop.test/v2/orders/created')
        ->and($recvOutcome->suspended)->toBeTrue()
        ->and($correlations->recorded)->toBe([
            ['id' => 'corr-777', 'channel' => 'https://events.shop.test/v2/orders/approved'],
        ]);
});
