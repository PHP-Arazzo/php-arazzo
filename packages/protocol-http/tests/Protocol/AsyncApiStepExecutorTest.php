<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Protocol;

use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiResolutionException;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Exceptions\RateLimitExceededException;
use Alama\Arazzo\Protocol\Http\Execution\AsyncApiStepExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\OutboundRateLimiter;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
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

class AsyncApiExecutorMockClient implements ClientInterface
{
    public ?RequestInterface $lastRequest = null;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->lastRequest = $request;

        return new Response(202);
    }
}

class AsyncApiExecutorMockPendingCorrelations implements PendingCorrelationRegistryInterface
{
    /** @var list<array{correlationId: string, executionId: string, stepId: string, channelPath: string}> */
    public array $created = [];

    public function create(string $correlationId, string $executionId, string $stepId, string $channelPath, ?int $timeoutSeconds = null): void
    {
        $this->created[] = compact('correlationId', 'executionId', 'stepId', 'channelPath');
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
}

function asyncApiExecutorDocument(): ArazzoDocument
{
    return new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);
}

it('supports steps with action send or receive, not steps without an action', function (): void {
    $executor = new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        new AsyncApiExecutorMockClient(),
    );

    $plainStep = new Step('s1', null, new StepTarget(), new StepFlow(), new StepIo());
    $sendStep = new Step('s2', null, new StepTarget(action: 'send'), new StepFlow(), new StepIo());
    $receiveStep = new Step('s3', null, new StepTarget(action: 'receive'), new StepFlow(), new StepIo());

    expect($executor->supports($plainStep, asyncApiExecutorDocument()))->toBeFalse();
    expect($executor->supports($sendStep, asyncApiExecutorDocument()))->toBeTrue();
    expect($executor->supports($receiveStep, asyncApiExecutorDocument()))->toBeTrue();
});

it('publishes and resolves immediately for action send', function (): void {
    $client = new AsyncApiExecutorMockClient();
    $httpFactory = new HttpFactory();
    $executor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy())
        ->withHostResolver(asyncApiStubHostResolver());

    $step = new Step(
        'publish-ride',
        null,
        StepTarget::async('send', 'https://broker.local/publish/rides'),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, asyncApiExecutorDocument(), 'exec_1');

    expect($outcome->suspended)->toBeFalse();
    expect($outcome->statusCode)->toBe(202);
    expect($client->lastRequest)->not->toBeNull()
        ->and($client->lastRequest->getMethod())->toBe('POST')
        ->and((string) $client->lastRequest->getUri())->toBe('https://broker.local/publish/rides');
});

it('compiles parameters and requestBody replacements into the message', function (): void {
    $client = new AsyncApiExecutorMockClient();
    $httpFactory = new HttpFactory();
    $executor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy())
        ->withHostResolver(asyncApiStubHostResolver());

    $step = new Step(
        'publish-order',
        null,
        StepTarget::async('send', 'https://broker.local/publish/orders?apiVersion=2'),
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('source', ParameterIn::Query, new SpecExpression('{$inputs.origin}')),
                new Parameter('X-Trace', ParameterIn::Header, 'trace-123'),
            ],
            requestBody: new RequestBody(
                'application/json',
                ['orderId' => 'old'],
                [new PayloadReplacement('/orderId', new SpecExpression('{$inputs.orderId}'))],
            ),
        ),
    );
    $context = new WorkflowContext('def_1', ['origin' => 'web', 'orderId' => 'ord_42'], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, asyncApiExecutorDocument(), 'exec_1');

    expect($outcome->statusCode)->toBe(202);
    expect($client->lastRequest)->not->toBeNull();

    $uri = $client->lastRequest->getUri();
    expect((string) $uri)->toContain('https://broker.local/publish/orders')
        ->and((string) $uri)->toContain('apiVersion=2')
        ->and((string) $uri)->toContain('source=web');

    $body = json_decode($client->lastRequest->getBody()->getContents(), true);
    expect($body)->toBe(['orderId' => 'ord_42'])
        ->and($client->lastRequest->getHeaderLine('X-Trace'))->toBe('trace-123');
});

it('resolves bare and interpolated runtime expressions in AsyncAPI send parameters and replacements with native types', function (): void {
    $client = new AsyncApiExecutorMockClient();
    $httpFactory = new HttpFactory();
    $executor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy())
        ->withHostResolver(asyncApiStubHostResolver());

    $step = new Step(
        'publish-audit',
        null,
        StepTarget::async('send', 'https://broker.local/publish/audit'),
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('source', ParameterIn::Query, '$inputs.origin'),
                new Parameter('X-Trace', ParameterIn::Header, 'trace-{$inputs.orderId}'),
            ],
            requestBody: new RequestBody(
                'application/json',
                ['total' => 0, 'label' => ''],
                [
                    new PayloadReplacement('/total', '$inputs.total'),
                    new PayloadReplacement('/label', 'order-{$inputs.orderId}'),
                ],
            ),
        ),
    );
    $context = new WorkflowContext('def_1', ['origin' => 'rpc', 'orderId' => 'ord_42', 'total' => 15], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, asyncApiExecutorDocument(), 'exec_1');

    expect($outcome->statusCode)->toBe(202)
        ->and((string) $client->lastRequest?->getUri())->toContain('source=rpc')
        ->and($client->lastRequest?->getHeaderLine('X-Trace'))->toBe('trace-ord_42')
        ->and(json_decode((string) $client->lastRequest?->getBody()->getContents(), true))->toBe([
            'total' => 15,
            'label' => 'order-ord_42',
        ]);
});

it('writes a PendingCorrelation and suspends for action receive', function (): void {
    $pendingCorrelations = new AsyncApiExecutorMockPendingCorrelations();
    $executor = new AsyncApiStepExecutor(
        $pendingCorrelations,
        Expression::make(),
        new AsyncApiExecutorMockClient(),
    );

    $step = new Step(
        'wait-for-ride',
        null,
        StepTarget::async('receive', 'channels/rides/created', new SpecExpression('{$inputs.correlationId}')),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', ['correlationId' => 'corr_abc'], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, asyncApiExecutorDocument(), 'exec_1');

    expect($outcome->suspended)->toBeTrue();
    expect($pendingCorrelations->created)->toHaveCount(1);
    expect($pendingCorrelations->created[0]['correlationId'])->toBe('corr_abc');
    expect($pendingCorrelations->created[0]['executionId'])->toBe('exec_1');
    expect($pendingCorrelations->created[0]['stepId'])->toBe('wait-for-ride');
    expect($pendingCorrelations->created[0]['channelPath'])->toBe('channels/rides/created');
});

it('throws when a receive step has no correlationId expression', function (): void {
    $executor = new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        new AsyncApiExecutorMockClient(),
    );

    $step = new Step('wait', null, StepTarget::async('receive', 'channels/x'), new StepFlow(), new StepIo());
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    expect(fn () => $executor->execute($step, $context, asyncApiExecutorDocument(), 'exec_1'))
        ->toThrow(\LogicException::class);
});

it('dereferences channelPath against AsyncAPI source document on send', function (): void {
    $sourceDesc = new SourceDescription('eventsBroker', 'https://specs.test/asyncapi.json', SourceType::Asyncapi);
    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [$sourceDesc], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);

    $sourceDoc = new SourceDocument(
        'eventsBroker',
        SourceType::Asyncapi,
        'https://specs.test/asyncapi.json',
        [
            'asyncapi' => '3.0.0',
            'servers' => [
                'production' => [
                    'host' => 'api.events.test:443',
                    'pathname' => '/hub',
                    'protocol' => 'https',
                ],
            ],
            'channels' => [
                'rideEvents' => [
                    'address' => 'rides/requested',
                ],
            ],
        ],
    );

    $sources = Sources::make()->withDocument($sourceDoc);
    $resolver = AsyncApiOperationResolver::make($sources);
    $client = new AsyncApiExecutorMockClient();
    $httpFactory = new HttpFactory();

    $executor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
        $resolver,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy())
        ->withHostResolver(asyncApiStubHostResolver());

    $step = new Step(
        'request-ride',
        null,
        StepTarget::async('send', '{$sourceDescriptions.eventsBroker.url}#/channels/rideEvents'),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, $doc, 'exec_1');

    expect($outcome->suspended)->toBeFalse()
        ->and($outcome->statusCode)->toBe(202)
        ->and((string) $client->lastRequest->getUri())->toBe('https://api.events.test/hub/rides/requested');
});

it('dereferences channelPath against AsyncAPI source document on receive and stores concrete target', function (): void {
    $sourceDesc = new SourceDescription('eventsBroker', 'https://specs.test/asyncapi.json', SourceType::Asyncapi);
    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [$sourceDesc], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);

    $sourceDoc = new SourceDocument(
        'eventsBroker',
        SourceType::Asyncapi,
        'https://specs.test/asyncapi.json',
        [
            'asyncapi' => '3.0.0',
            'servers' => [
                'production' => [
                    'host' => 'api.events.test:443',
                    'pathname' => '/hub',
                    'protocol' => 'https',
                ],
            ],
            'channels' => [
                'rideConfirmations' => [
                    'address' => 'rides/confirmed',
                ],
            ],
        ],
    );

    $sources = Sources::make()->withDocument($sourceDoc);
    $resolver = AsyncApiOperationResolver::make($sources);
    $pendingCorrelations = new AsyncApiExecutorMockPendingCorrelations();

    $executor = new AsyncApiStepExecutor(
        $pendingCorrelations,
        Expression::make(),
        new AsyncApiExecutorMockClient(),
        null,
        null,
        null,
        $resolver,
    );

    $step = new Step(
        'wait-for-confirmation',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.eventsBroker.url}#/channels/rideConfirmations', new SpecExpression('{$inputs.correlationId}')),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', ['correlationId' => 'ride-999'], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, $doc, 'exec_1');

    expect($outcome->suspended)->toBeTrue()
        ->and($pendingCorrelations->created)->toHaveCount(1)
        ->and($pendingCorrelations->created[0]['correlationId'])->toBe('ride-999')
        ->and($pendingCorrelations->created[0]['channelPath'])->toBe('https://api.events.test:443/hub/rides/confirmed');
});

it('throws AsyncApiResolutionException when channelPath names a missing channel in AsyncAPI document', function (): void {
    $sourceDesc = new SourceDescription('eventsBroker', 'https://specs.test/asyncapi.json', SourceType::Asyncapi);
    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [$sourceDesc], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);

    $sourceDoc = new SourceDocument(
        'eventsBroker',
        SourceType::Asyncapi,
        'https://specs.test/asyncapi.json',
        [
            'asyncapi' => '3.0.0',
            'channels' => [
                'existingChannel' => ['address' => 'existing'],
            ],
        ],
    );

    $sources = Sources::make()->withDocument($sourceDoc);
    $resolver = AsyncApiOperationResolver::make($sources);
    $httpFactory = new HttpFactory();

    $executor = new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        new AsyncApiExecutorMockClient(),
        $httpFactory,
        $httpFactory,
        $httpFactory,
        $resolver,
    );

    $step = new Step(
        'bad-step',
        null,
        StepTarget::async('send', '{$sourceDescriptions.eventsBroker.url}#/channels/nonExistent'),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    expect(fn () => $executor->execute($step, $context, $doc, 'exec_1'))
        ->toThrow(AsyncApiResolutionException::class);
});

it('rejects Arazzo 1.0 documents with unsupportedSpecVersion', function (): void {
    $executor = new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        new AsyncApiExecutorMockClient(),
    );

    $v1Doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [], [], new Components([], [], [], []), [], null, SpecVersion::V1_0);
    $step = new Step('s1', null, StepTarget::async('send', 'https://example.com'), new StepFlow(), new StepIo());
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    expect(fn () => $executor->execute($step, $context, $v1Doc, 'exec_1'))
        ->toThrow(AsyncApiStepException::class);
});

it('handles resolver fallback, unresolvable target URLs, and missing channelPaths', function (): void {
    $client = new AsyncApiExecutorMockClient();
    $httpFactory = new HttpFactory();
    $pendingCorrelations = new AsyncApiExecutorMockPendingCorrelations();

    $throwingResolver = new class(Sources::make()) extends AsyncApiOperationResolver
    {
        public function supportsStep(Step $step, ArazzoDocument $document): bool
        {
            return true;
        }

        public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
        {
            throw new \RuntimeException('Resolver failure');
        }

        public function resolveTargetUrl(Step $step, ?WorkflowContext $context, ArazzoDocument $document): string
        {
            throw new \RuntimeException('Target resolution failure');
        }
    };

    $executor = (new AsyncApiStepExecutor(
        $pendingCorrelations,
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
        $throwingResolver,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy())
        ->withHostResolver(asyncApiStubHostResolver());

    $doc = asyncApiExecutorDocument();
    $context = new WorkflowContext('def_1', ['id' => '123'], [], [], 'wf_1', 'exec_1');

    // 1. Send with direct URL falls back when resolver throws generic exception
    $directSendStep = new Step('direct-send', null, StepTarget::async('send', 'https://direct.example.com/events'), new StepFlow(), new StepIo());
    $outcome = $executor->execute($directSendStep, $context, $doc, 'exec_1');
    expect($outcome->suspended)->toBeFalse()
        ->and($outcome->statusCode)->toBe(202)
        ->and((string) $client->lastRequest->getUri())->toBe('https://direct.example.com/events');

    // 2. Send with non-URL channelPath throws unresolvableChannelTarget when resolver fails
    $nonUrlSendStep = new Step('bad-send', null, StepTarget::async('send', 'customBrokerChannel'), new StepFlow(), new StepIo());
    expect(fn () => $executor->execute($nonUrlSendStep, $context, $doc, 'exec_1'))
        ->toThrow(ExecutionException::class);

    // 3. Send with missing channelPath throws missingSendChannelPath
    $nullSendStep = new Step('null-send', null, new StepTarget(action: 'send'), new StepFlow(), new StepIo());
    expect(fn () => $executor->execute($nullSendStep, $context, $doc, 'exec_1'))
        ->toThrow(AsyncApiStepException::class);

    // 4. Send where resolver returns non-http target URL throws unresolvableChannelTarget
    $relativeResolver = new class(Sources::make()) extends AsyncApiOperationResolver
    {
        public function supportsStep(Step $step, ArazzoDocument $document): bool
        {
            return true;
        }

        public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
        {
            return new ResolvedOperation(
                new SourceDescription('src', 'https://example.com', SourceType::Asyncapi),
                new NormalizedOpenApiOperation(
                    path: 'orders/created',
                    method: 'POST',
                    resolvedServerUrl: null,
                    pathParameters: [],
                    queryParameters: [],
                    headerParameters: [],
                    cookieParameters: [],
                    requestBodies: [],
                    responses: [],
                ),
                'op',
            );
        }

        public function resolveTargetUrl(Step $step, ?WorkflowContext $context, ArazzoDocument $document): string
        {
            return 'orders/created';
        }
    };
    $relativeExecutor = new AsyncApiStepExecutor(
        $pendingCorrelations,
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
        $relativeResolver,
    );
    expect(fn () => $relativeExecutor->execute($nonUrlSendStep, $context, $doc, 'exec_1'))
        ->toThrow(ExecutionException::class);

    // 5. Receive step falls back to raw channelPath when resolver throws generic exception
    $receiveStep = new Step(
        'recv-step',
        null,
        StepTarget::async('receive', 'rawChannelAddress', new SpecExpression('$inputs.id')),
        new StepFlow(),
        new StepIo(),
    );
    $receiveOutcome = $executor->execute($receiveStep, $context, $doc, 'exec_1');
    expect($receiveOutcome->suspended)->toBeTrue()
        ->and($pendingCorrelations->created[count($pendingCorrelations->created) - 1]['channelPath'])->toBe('rawChannelAddress');

    // 6. Receive step rethrows AsyncApiResolutionException when resolver throws it
    $resolutionExceptionResolver = new class(Sources::make()) extends AsyncApiOperationResolver
    {
        public function supportsStep(Step $step, ArazzoDocument $document): bool
        {
            return true;
        }

        public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
        {
            throw AsyncApiResolutionException::channelNotFound('badCh', 'src');
        }

        public function resolveTargetUrl(Step $step, ?WorkflowContext $context, ArazzoDocument $document): string
        {
            throw AsyncApiResolutionException::channelNotFound('badCh', 'src');
        }
    };
    $throwingResolutionExecutor = new AsyncApiStepExecutor(
        $pendingCorrelations,
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
        $resolutionExceptionResolver,
    );
    expect(fn () => $throwingResolutionExecutor->execute($receiveStep, $context, $doc, 'exec_1'))
        ->toThrow(AsyncApiResolutionException::class);
});

function asyncApiUnsafeClientPolicy(?OutboundSafetyPolicy $safety = null): HttpPolicy
{
    $base = $safety ?? OutboundSafetyPolicy::default();

    return HttpPolicy::default()->withSafety(
        $base->withTransfer($base->transfer->withAllowUnsafeClient(true)),
    );
}

function asyncApiStubHostResolver(array $map = []): HostResolver
{
    return new class($map) extends HostResolver
    {
        /** @param array<string, list<string>> $map */
        public function __construct(private readonly array $map) {}

        public function resolveIps(string $host): array
        {
            return $this->map[strtolower($host)] ?? ['93.184.216.34'];
        }
    };
}

test('it_enforces_http_policy_outbound_safety_guard', function (): void {
    $dispatched = 0;
    $client = new class($dispatched) implements ClientInterface
    {
        public function __construct(public int &$dispatched) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->dispatched++;

            return new Response(202);
        }
    };

    $httpFactory = new HttpFactory();
    $policy = HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withNetwork(
            NetworkPolicy::default()->withBlockLinkLocal(true),
        ),
    );

    $executor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))->withPolicy($policy);

    $step = new Step(
        'ssrf-publish',
        null,
        StepTarget::async('send', 'http://169.254.169.254/publish'),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    try {
        $executor->execute($step, $context, asyncApiExecutorDocument(), 'exec_1');
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe('transport.denied_host');
    }

    expect($dispatched)->toBe(0);
});

test('it_applies_source_policy_on_asyncapi_dispatch', function (): void {
    $sourceDesc = new SourceDescription('eventsBroker', 'https://specs.test/asyncapi.json', SourceType::Asyncapi);
    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [$sourceDesc], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);

    $sourceDoc = new SourceDocument(
        'eventsBroker',
        SourceType::Asyncapi,
        'https://specs.test/asyncapi.json',
        [
            'asyncapi' => '3.0.0',
            'servers' => [
                'production' => [
                    'host' => 'api.events.test:443',
                    'pathname' => '/hub',
                    'protocol' => 'https',
                ],
            ],
            'channels' => [
                'rideEvents' => [
                    'address' => 'rides/requested',
                ],
            ],
        ],
    );

    $client = new AsyncApiExecutorMockClient();
    $httpFactory = new HttpFactory();
    $resolver = AsyncApiOperationResolver::make(Sources::make()->withDocument($sourceDoc));

    $executor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
        $resolver,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy())
        ->withHostResolver(asyncApiStubHostResolver());

    $step = new Step(
        'publish-ride',
        null,
        StepTarget::async('send', '{$sourceDescriptions.eventsBroker.url}#/channels/rideEvents'),
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('X-Explicit', ParameterIn::Header, 'from-step'),
            ],
        ),
    );

    $sourcePolicy = SourcePolicy::default()
        ->withServer('https://{env}.override.events.test/v2')
        ->withServerVariables(['env' => 'staging'])
        ->withHeader('X-Tenant', 'acme')
        ->withHeader('X-Explicit', 'ignored-default')
        ->withCredential('bearerAuth', Credential::bearer('super-secret-bearer-token'))
        ->withCredential('X-API-Key', Credential::apiKey('secret-api-key'));

    $context = (new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1'))
        ->withActiveSourcePolicy($sourcePolicy);

    $outcome = $executor->execute($step, $context, $doc, 'exec_1');

    expect($outcome->statusCode)->toBe(202)
        ->and($outcome->request)->toBeNull()
        ->and($client->lastRequest)->not->toBeNull()
        ->and((string) $client->lastRequest->getUri())->toBe('https://staging.override.events.test/v2/rides/requested')
        ->and($client->lastRequest->getHeaderLine('Authorization'))->toBe('Bearer super-secret-bearer-token')
        ->and($client->lastRequest->getHeaderLine('X-API-Key'))->toBe('secret-api-key')
        ->and($client->lastRequest->getHeaderLine('X-Tenant'))->toBe('acme')
        ->and($client->lastRequest->getHeaderLine('X-Explicit'))->toBe('from-step');

    $serializedContext = json_encode($context->toArray(), JSON_THROW_ON_ERROR);
    expect($serializedContext)->not->toContain('super-secret-bearer-token')
        ->and($serializedContext)->not->toContain('secret-api-key')
        ->and($context->getStepRequest('publish-ride'))->toBeNull();
});

it('enforces C1: only SafeHttpDispatcher invokes sendRequest in packages/protocol-http/src', function (): void {
    $srcDir = realpath(__DIR__.'/../../src');
    expect($srcDir)->not->toBeFalse();

    $matches = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());
        if (str_contains($contents, '->sendRequest(')) {
            $matches[] = str_replace('\\', '/', substr($file->getPathname(), strlen($srcDir) + 1));
        }
    }

    expect($matches)->toBe(['Execution/SafeHttpDispatcher.php']);
});

it('enforces RedirectPolicy, TransferPolicy maxResponseBytes, OutboundRateLimiter, and non-Guzzle opt-in on AsyncAPI send', function (): void {
    $httpFactory = new HttpFactory();
    $step = new Step(
        'publish-checked',
        null,
        StepTarget::async('send', 'https://broker.example.com/publish'),
        new StepFlow(),
        new StepIo(),
    );
    $doc = asyncApiExecutorDocument();
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    // 1. Default policy rejects non-Guzzle PSR-18 client with zero calls
    $nonGuzzleCalls = 0;
    $nonGuzzleClient = new class($nonGuzzleCalls) implements ClientInterface
    {
        public function __construct(public int &$calls) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;

            return new Response(202);
        }
    };
    $defaultExecutor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $nonGuzzleClient,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))->withHostResolver(asyncApiStubHostResolver());

    expect(fn () => $defaultExecutor->execute($step, $context, $doc, 'exec_1'))
        ->toThrow(HttpPolicyViolationException::class)
        ->and($nonGuzzleCalls)->toBe(0);

    // 2. RedirectPolicy blocks cross-origin credential leakage and enforces maxRedirects
    $redirectRequests = [];
    $redirectClient = new class($redirectRequests) implements ClientInterface
    {
        /** @param list<RequestInterface> $requests */
        public function __construct(public array &$requests) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->requests[] = $request;
            if (count($this->requests) === 1) {
                return new Response(307, ['Location' => 'https://other.example.com/publish']);
            }

            return new Response(202);
        }
    };
    $redirectExecutor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $redirectClient,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy(
            OutboundSafetyPolicy::default()->withRedirects(RedirectPolicy::default()->withMaxRedirects(2)),
        ))
        ->withHostResolver(asyncApiStubHostResolver());

    $credCtx = $context->withActiveSourcePolicy(
        SourcePolicy::default()
            ->withCredential('auth', Credential::bearer('top-secret'))
            ->withCredential('X-API-Key', Credential::apiKey('key-123')),
    );
    $redirectOutcome = $redirectExecutor->execute($step, $credCtx, $doc, 'exec_1');
    expect($redirectOutcome->statusCode)->toBe(202)
        ->and($redirectRequests)->toHaveCount(2)
        ->and($redirectRequests[0]->getHeaderLine('Authorization'))->toBe('Bearer top-secret')
        ->and($redirectRequests[0]->getHeaderLine('X-API-Key'))->toBe('key-123')
        ->and($redirectRequests[1]->hasHeader('Authorization'))->toBeFalse()
        ->and($redirectRequests[1]->hasHeader('X-API-Key'))->toBeFalse();

    // 3. TransferPolicy enforces maxResponseBytes
    $oversizedClient = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(202, [], str_repeat('x', 128));
        }
    };
    $cappedExecutor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $oversizedClient,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy(
            OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withMaxResponseBytes(32)),
        ))
        ->withHostResolver(asyncApiStubHostResolver());

    expect(fn () => $cappedExecutor->execute($step, $context, $doc, 'exec_1'))
        ->toThrow(HttpPolicyViolationException::class);

    // 4. OutboundRateLimiter enforces fail-fast rate limit
    $rlClient = new AsyncApiExecutorMockClient();
    $rateLimiter = new OutboundRateLimiter();
    $rlExecutor = (new AsyncApiStepExecutor(
        new AsyncApiExecutorMockPendingCorrelations(),
        Expression::make(),
        $rlClient,
        $httpFactory,
        $httpFactory,
        $httpFactory,
    ))
        ->withPolicy(asyncApiUnsafeClientPolicy()->withRateLimit(
            RateLimitPolicy::default()->withRateLimit(1.0, 1)->withFailFast(true),
        ))
        ->withRateLimiter($rateLimiter)
        ->withHostResolver(asyncApiStubHostResolver());

    expect($rlExecutor->execute($step, $context, $doc, 'exec_1')->statusCode)->toBe(202);
    expect(fn () => $rlExecutor->execute($step, $context, $doc, 'exec_1'))
        ->toThrow(RateLimitExceededException::class);
});

it('propagates HttpPolicy and shared OutboundRateLimiter through HttpProtocol::asyncExecutor()', function (): void {
    $dispatched = 0;
    $client = new class($dispatched) implements ClientInterface
    {
        public function __construct(public int &$dispatched) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->dispatched++;

            return new Response(202);
        }
    };

    $httpFactory = new HttpFactory();
    $protocol = HttpProtocol::make($client, $httpFactory)
        ->withPolicy(HttpPolicy::default()->withSafety(
            OutboundSafetyPolicy::default()->withNetwork(NetworkPolicy::default()->withBlockLinkLocal(true)),
        ));

    $executor = $protocol->asyncExecutor();
    $step = new Step(
        'ssrf-via-protocol',
        null,
        StepTarget::async('send', 'http://169.254.169.254/latest/meta-data/'),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    expect(fn () => $executor->execute($step, $context, asyncApiExecutorDocument(), 'exec_1'))
        ->toThrow(HttpPolicyViolationException::class)
        ->and($dispatched)->toBe(0);
});

it('applies per-source HttpPolicy overrides and SourcePolicy server overrides on AsyncAPI send and receive', function (): void {
    $sourceDesc = new SourceDescription('eventsBroker', 'https://specs.test/asyncapi.json', SourceType::Asyncapi);
    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [$sourceDesc], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);

    $sourceDoc = new SourceDocument(
        'eventsBroker',
        SourceType::Asyncapi,
        'https://specs.test/asyncapi.json',
        [
            'asyncapi' => '3.0.0',
            'servers' => [
                'production' => [
                    'host' => 'api.events.test',
                    'protocol' => 'https',
                ],
            ],
            'channels' => [
                'rideEvents' => [
                    'address' => 'rides/requested',
                ],
            ],
        ],
    );

    $client = new AsyncApiExecutorMockClient();
    $httpFactory = new HttpFactory();
    $pendingCorrelations = new AsyncApiExecutorMockPendingCorrelations();
    $resolver = AsyncApiOperationResolver::make(Sources::make()->withDocument($sourceDoc));

    $policy = asyncApiUnsafeClientPolicy()->withSourceOverride(
        'eventsBroker',
        asyncApiUnsafeClientPolicy(
            OutboundSafetyPolicy::default()->withNetwork(
                NetworkPolicy::default()->withDeniedHosts(['api.events.test']),
            ),
        ),
    );

    $executor = (new AsyncApiStepExecutor(
        $pendingCorrelations,
        Expression::make(),
        $client,
        $httpFactory,
        $httpFactory,
        $httpFactory,
        $resolver,
    ))
        ->withPolicy($policy)
        ->withHostResolver(asyncApiStubHostResolver());

    $sendStep = new Step(
        'denied-send',
        null,
        StepTarget::async('send', '{$sourceDescriptions.eventsBroker.url}#/channels/rideEvents'),
        new StepFlow(),
        new StepIo(),
    );
    $context = new WorkflowContext('def_1', ['corr' => 'c-1'], [], [], 'wf_1', 'exec_1');

    expect(fn () => $executor->execute($sendStep, $context, $doc, 'exec_1'))
        ->toThrow(HttpPolicyViolationException::class)
        ->and($client->lastRequest)->toBeNull();

    // Receive step honors SourcePolicy server override consistently
    $receiveStep = new Step(
        'receive-override',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.eventsBroker.url}#/channels/rideEvents', new SpecExpression('{$inputs.corr}')),
        new StepFlow(),
        new StepIo(),
    );
    $overrideContext = $context->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://staging.events.test/hub'),
    );
    $receiveOutcome = $executor->execute($receiveStep, $overrideContext, $doc, 'exec_1');

    expect($receiveOutcome->suspended)->toBeTrue()
        ->and($pendingCorrelations->created[0]['channelPath'])->toBe('https://staging.events.test/hub/rides/requested');
});
