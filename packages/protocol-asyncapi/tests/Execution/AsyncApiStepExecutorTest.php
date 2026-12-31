<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\AsyncApi\Execution;

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Async\AsyncTransportCapabilities;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Exceptions\TransportException;
use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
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
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\AsyncApi\AsyncApiProtocol;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiChannelResolver;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiInboundEvaluator;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiStepDispatcher;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiStepExecutor;
use Alama\Arazzo\Protocol\AsyncApi\Plugins\Protocol\AsyncApiProtocolExtension;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;
use Alama\Arazzo\Protocol\AsyncApi\Resolver\AsyncApiOperationResolver;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

final class ScriptedBrokerTransport implements AsyncTransportPluginInterface
{
    /** @var list<AsyncOutboundMessage> */
    public array $sent = [];

    /** @var list<AsyncReceiveRequest> */
    public array $receivedRequests = [];

    /**
     * @param  list<string>  $protocols
     * @param  list<?AsyncInboundMessage>  $inboundQueue
     */
    public function __construct(
        private readonly array $protocols,
        private readonly bool $blockingReceive,
        private array $inboundQueue = [],
    ) {}

    public function name(): string
    {
        return 'scripted-broker';
    }

    public function priority(): int
    {
        return 10;
    }

    public function protocols(): array
    {
        return $this->protocols;
    }

    public function supportsProtocol(string $protocol): bool
    {
        return in_array(strtolower($protocol), $this->protocols, true);
    }

    public function capabilities(): AsyncTransportCapabilities
    {
        return new AsyncTransportCapabilities(blockingReceive: $this->blockingReceive);
    }

    public function send(AsyncOutboundMessage $message): AsyncSendReceipt
    {
        $this->sent[] = $message;

        return new AsyncSendReceipt(statusCode: 200, headers: ['x-broker' => 'ok']);
    }

    public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage
    {
        $this->receivedRequests[] = $request;

        return array_shift($this->inboundQueue);
    }
}

final class RecordingCorrelations implements PendingCorrelationRegistryInterface
{
    /** @var list<array{correlationId: string, executionId: string, stepId: string, channelPath: string, timeout: ?int}> */
    public array $created = [];

    public function create(string $correlationId, string $executionId, string $stepId, string $channelPath, ?int $timeoutSeconds = null): void
    {
        $this->created[] = [
            'correlationId' => $correlationId,
            'executionId' => $executionId,
            'stepId' => $stepId,
            'channelPath' => $channelPath,
            'timeout' => $timeoutSeconds,
        ];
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

function onboardingAsyncDoc(): array
{
    $sourceDesc = new SourceDescription('broker', 'https://specs.test/onboarding.yaml', SourceType::Asyncapi);
    $doc = new ArazzoDocument('1.0.0', new Info('Onboarding', null, null, '1.0'), [$sourceDesc], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);

    $sourceDoc = new SourceDocument(
        'broker',
        SourceType::Asyncapi,
        'https://specs.test/onboarding.yaml',
        [
            'asyncapi' => '3.0.0',
            'servers' => [
                'mosquitto' => ['host' => 'broker.example.com:1883', 'protocol' => 'mqtt'],
            ],
            'channels' => [
                'detailsSupplied' => ['address' => 'onboarding/{customerId}/details-supplied'],
                'customerOnboarded' => ['address' => 'onboarding/{customerId}/onboarded'],
            ],
        ],
    );

    return [$doc, Sources::make()->withDocument($sourceDoc)];
}

it('executes send and blocking receive without correlationId, binding $message.payload and $message.header', function (): void {
    [$doc, $sources] = onboardingAsyncDoc();

    $inbound = new AsyncInboundMessage(
        payload: ['customerId' => 'c-42', 'taxId' => 'TX-9001', 'verified' => true],
        headers: ['x-correlation' => 'corr-header-7'],
        contentType: 'application/json',
        rawBody: '{"customerId":"c-42","taxId":"TX-9001","verified":true}',
    );
    $mqttTransport = new ScriptedBrokerTransport(['mqtt', 'mqtts'], blockingReceive: true, inboundQueue: [$inbound]);

    $protocol = AsyncApiProtocol::make($sources, Expression::make())
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($mqttTransport))
        ->withPolicy(AsyncApiPolicy::default()->withDefaultReceiveTimeoutMs(15_000));

    $executor = $protocol->executor();

    $sendStep = new Step(
        'notifyOnboarded',
        null,
        StepTarget::async('send', '{$sourceDescriptions.broker.url}#/channels/customerOnboarded'),
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('customerId', ParameterIn::Path, '$inputs.customerId'),
                new Parameter('x-qos', ParameterIn::Header, '1'),
            ],
            requestBody: new RequestBody(
                'application/json',
                ['status' => 'pending'],
                [new PayloadReplacement('/status', 'active')],
            ),
        ),
    );

    $receiveStep = new Step(
        'waitDetails',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.broker.url}#/channels/detailsSupplied'),
        new StepFlow(timeout: 5_000),
        new StepIo(
            parameters: [new Parameter('customerId', ParameterIn::Path, '$inputs.customerId')],
            successCriteria: [
                new SuccessCriterion(null, '$message.payload#/verified == true', CriterionType::Simple),
            ],
            outputs: [
                'taxId' => new SpecExpression('$message.payload#/taxId'),
                'corrHeader' => new SpecExpression('$message.header.x-correlation'),
            ],
        ),
    );

    // Preflight passes without correlationId on a blocking-capable transport!
    $executor->preflight($sendStep, $doc);
    $executor->preflight($receiveStep, $doc);

    $context = new WorkflowContext('def-1', ['customerId' => 'c-42'], [], [], 'wf-1', 'exec-1');

    $sendOutcome = $executor->execute($sendStep, $context, $doc, 'exec-1');
    expect($sendOutcome->isResolved())->toBeTrue()
        ->and($mqttTransport->sent)->toHaveCount(1)
        ->and($mqttTransport->sent[0]->target->protocol)->toBe('mqtt')
        ->and($mqttTransport->sent[0]->target->brokerUri)->toBe('mqtt://broker.example.com:1883')
        ->and($mqttTransport->sent[0]->target->channelAddress)->toBe('onboarding/c-42/onboarded')
        ->and($mqttTransport->sent[0]->envelope->headers)->toBe(['x-qos' => '1'])
        ->and($mqttTransport->sent[0]->envelope->payload)->toBe(['status' => 'active']);

    $recvOutcome = $executor->execute($receiveStep, $context, $doc, 'exec-1');
    expect($recvOutcome->isResolved())->toBeTrue()
        ->and($recvOutcome->statusCode)->toBe(200)
        ->and($recvOutcome->outputs)->toBe([
            'taxId' => 'TX-9001',
            'corrHeader' => 'corr-header-7',
        ])
        ->and($recvOutcome->responseHeaders)->toBe(['x-correlation' => 'corr-header-7'])
        ->and($mqttTransport->receivedRequests)->toHaveCount(1)
        ->and($mqttTransport->receivedRequests[0]->timeoutMs)->toBe(5_000)
        ->and($mqttTransport->receivedRequests[0]->target->channelAddress)->toBe('onboarding/c-42/details-supplied');
});

it('succeeds blocking receive when successCriteria is empty and returns failed outcomes on timeout or criteria mismatch', function (): void {
    [$doc, $sources] = onboardingAsyncDoc();

    $mqttTransport = new ScriptedBrokerTransport(
        ['mqtt'],
        blockingReceive: true,
        inboundQueue: [
            new AsyncInboundMessage(payload: ['ok' => true]),
            null,
            new AsyncInboundMessage(payload: ['ok' => false]),
        ],
    );

    $executor = AsyncApiProtocol::make($sources, Expression::make())
        ->withTransport($mqttTransport)
        ->withPolicy(AsyncApiPolicy::default()->withDefaultReceiveTimeoutMs(7_500))
        ->executor();

    $context = new WorkflowContext('def-1', ['customerId' => 'c-1'], [], [], 'wf-1', 'exec-1');

    // 1. Empty successCriteria passes on message receipt and defaults to policy timeoutMs.
    $noCriteriaStep = new Step(
        'waitPlain',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.broker.url}#/channels/detailsSupplied'),
        new StepFlow(),
        new StepIo(parameters: [new Parameter('customerId', ParameterIn::Path, '$inputs.customerId')]),
    );
    $ok = $executor->execute($noCriteriaStep, $context, $doc, 'exec-1');
    expect($ok->isResolved())->toBeTrue()
        ->and($mqttTransport->receivedRequests[0]->timeoutMs)->toBe(7_500);

    // 2. Null return on receive() yields typed TransportException timeout failure.
    $timeout = $executor->execute($noCriteriaStep, $context, $doc, 'exec-1');
    expect($timeout->isFailed())->toBeTrue()
        ->and($timeout->failureCategory)->toBe('transport')
        ->and($timeout->exception)->toBeInstanceOf(TransportException::class);

    // 3. Unmet criteria returns resolved outcome preserving payload so Runner owns criteria and conditional onFailure.
    $criteriaStep = new Step(
        'waitChecked',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.broker.url}#/channels/detailsSupplied'),
        new StepFlow(),
        new StepIo(
            parameters: [new Parameter('customerId', ParameterIn::Path, '$inputs.customerId')],
            successCriteria: [new SuccessCriterion(null, '$message.payload#/ok == true', CriterionType::Simple)],
        ),
    );
    $criteriaOutcome = $executor->execute($criteriaStep, $context, $doc, 'exec-1');
    expect($criteriaOutcome->isResolved())->toBeTrue()
        ->and($criteriaOutcome->responseBody)->toBe(['ok' => false]);
});

it('runs blocking receive inside synchronous Runner::run() with empty criteria and $message outputs', function (): void {
    $yaml = <<<'YAML'
        arazzo: "1.1.0"
        info:
          title: Sync MQTT Receive
          version: "1.0"
        sourceDescriptions: []
        workflows:
          - workflowId: mqttFlow
            steps:
              - stepId: awaitEvent
                action: receive
                channelPath: mqtt://broker.example.com:1883/orders/42
                timeout: 2500
                outputs:
                  taxId: "$message.payload#/taxId"
            outputs:
              taxId: "$steps.awaitEvent.outputs.taxId"
        YAML;

    $doc = Document::make()->loadFromYaml($yaml);
    $transport = new ScriptedBrokerTransport(
        ['mqtt'],
        blockingReceive: true,
        inboundQueue: [new AsyncInboundMessage(payload: ['taxId' => 'TAX-777'])],
    );

    $asyncApi = AsyncApiProtocol::make()
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($transport));

    $result = Runner::make()
        ->withExecutor($asyncApi->executor())
        ->run($doc, 'mqttFlow');

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->outputs)->toBe(['taxId' => 'TAX-777'])
        ->and($transport->receivedRequests[0]->timeoutMs)->toBe(2500);
});

it('enforces dual-mode suspension, push-only correlationId preflight, and allowBlocking policy', function (): void {
    [$doc, $sources] = onboardingAsyncDoc();
    $correlations = new RecordingCorrelations();

    // 1. Push-only transport requires correlationId at preflight and suspends when present.
    $pushOnly = new ScriptedBrokerTransport(['https'], blockingReceive: false);
    $pushExecutor = AsyncApiProtocol::make($sources)
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($pushOnly))
        ->withCorrelations($correlations)
        ->executor();

    $noCorrHttps = new Step('waitPushNoCorr', null, StepTarget::async('receive', 'https://hooks.test/cb'), new StepFlow(), new StepIo());
    expect(fn () => $pushExecutor->preflight($noCorrHttps, $doc))->toThrow(AsyncApiStepException::class);

    $withCorrHttps = new Step('waitPushCorr', null, StepTarget::async('receive', 'https://hooks.test/cb', new SpecExpression('$inputs.corr')), new StepFlow(), new StepIo());
    $pushExecutor->preflight($withCorrHttps, $doc);
    $suspended = $pushExecutor->execute($withCorrHttps, new WorkflowContext('d', ['corr' => 'c-1'], [], [], 'w', 'e1'), $doc, 'e1');
    expect($suspended->suspended)->toBeTrue()
        ->and($correlations->created)->toHaveCount(1);

    // 2. Blocking-capable transport with pendingCorrelations and NO correlationId still blocks!
    $mqttTransport = new ScriptedBrokerTransport(['mqtt'], blockingReceive: true, inboundQueue: [new AsyncInboundMessage(['done' => true])]);
    $dualExecutor = AsyncApiProtocol::make($sources)
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($mqttTransport))
        ->withCorrelations($correlations)
        ->executor();

    $noCorrMqtt = new Step(
        'waitMqttNoCorr',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.broker.url}#/channels/detailsSupplied'),
        new StepFlow(),
        new StepIo(parameters: [new Parameter('customerId', ParameterIn::Path, 'cust-1')]),
    );
    $blockingResult = $dualExecutor->execute($noCorrMqtt, new WorkflowContext('d'), $doc, 'e1');
    expect($blockingResult->isResolved())->toBeTrue()
        ->and($correlations->created)->toHaveCount(1);

    // 3. Disabling allowBlocking rejects blocking receive.
    $disabledBlocking = AsyncApiProtocol::make($sources)
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($mqttTransport))
        ->withPolicy(AsyncApiPolicy::default()->withAllowBlockingReceive(false))
        ->executor();
    expect(fn () => $disabledBlocking->execute($noCorrMqtt, new WorkflowContext('d'), $doc, 'e1'))
        ->toThrow(AsyncApiStepException::class);

    // 4. Unsupported protocol throws typed AsyncApiStepException.
    $noAmqpExecutor = AsyncApiProtocol::make($sources)
        ->withTransports(AsyncTransportRegistry::empty())
        ->executor();
    $amqpSend = new Step('sendAmqp', null, StepTarget::async('send', 'amqp://broker.test/q'), new StepFlow(), new StepIo());
    expect(fn () => $noAmqpExecutor->execute($amqpSend, new WorkflowContext('d'), $doc, 'e1'))
        ->toThrow(AsyncApiStepException::class);

    // 5. AsyncApiProtocolExtension wires policy and executor into ProtocolBindings.
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200);
        }
    };
    $factory = new HttpFactory();
    $protocolContext = ProtocolContext::from(
        expression: Expression::make(),
        sources: $sources,
        transport: TransportContext::fromPsrClient($client, $factory, correlations: $correlations),
        observability: ObservabilityContext::make()->withLogger(new NullLogger()),
        policies: [AsyncApiPolicy::class => AsyncApiPolicy::default()->withDefaultReceiveTimeoutMs(12_000)],
    );

    $extension = (new AsyncApiProtocolExtension())
        ->withPolicy(AsyncApiPolicy::default())
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($mqttTransport));

    $bindings = $extension->register($protocolContext, new ProtocolBindings());
    expect($bindings->executors)->toHaveCount(1)
        ->and($bindings->executors[0]->protocol())->toBe('asyncapi');

    // 6. SourcePolicy server override applies to non-HTTP protocols too.
    $overrideStep = new Step(
        'waitMqttOverride',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.broker.url}#/channels/detailsSupplied'),
        new StepFlow(),
        new StepIo(parameters: [new Parameter('customerId', ParameterIn::Path, '$inputs.customerId')]),
    );
    $overrideContext = (new WorkflowContext('d', ['customerId' => 'c-88']))
        ->withActiveSourcePolicy(SourcePolicy::default()->withServer('mqtts://override.broker:8883'));
    $mqttsTransport = new ScriptedBrokerTransport(['mqtts'], blockingReceive: true, inboundQueue: [new AsyncInboundMessage(['ok' => true])]);
    $overrideExecutor = AsyncApiProtocol::make($sources)
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($mqttsTransport))
        ->executor();
    $overrideOutcome = $overrideExecutor->execute($overrideStep, $overrideContext, $doc, 'e1');
    expect($overrideOutcome->isResolved())->toBeTrue()
        ->and($mqttsTransport->receivedRequests[0]->target->targetUrl)->toBe('mqtts://override.broker:8883/onboarding/c-88/details-supplied');
});

it('preserves $message.payload on blocking receive criteria mismatch so conditional onFailure goto succeeds in Runner::run()', function (): void {
    $yaml = <<<'YAML'
        arazzo: "1.1.0"
        info:
          title: Conditional OnFailure Receive
          version: "1.0"
        sourceDescriptions: []
        workflows:
          - workflowId: decisionFlow
            steps:
              - stepId: waitDecision
                action: receive
                channelPath: mqtt://broker.example.com:1883/kyc/decision
                successCriteria:
                  - condition: "$message.payload#/status == 'accepted'"
                onFailure:
                  - name: routeRejected
                    type: goto
                    stepId: handleRejected
                    criteria:
                      - condition: "$message.payload#/status == 'rejected'"
              - stepId: confirmAccepted
                action: send
                channelPath: mqtt://broker.example.com:1883/kyc/accepted
                onSuccess:
                  - name: doneAccepted
                    type: end
              - stepId: handleRejected
                action: send
                channelPath: mqtt://broker.example.com:1883/kyc/rejected
                requestBody:
                  payload:
                    reason: "pending"
                  replacements:
                    - target: /reason
                      value: "$steps.waitDecision.response.body#/reason"
                outputs:
                  rejectionReason: "$steps.waitDecision.response.body#/reason"
            outputs:
              rejectionReason: "$steps.handleRejected.outputs.rejectionReason"
        YAML;

    $doc = Document::make()->loadFromYaml($yaml);
    $transport = new ScriptedBrokerTransport(
        ['mqtt'],
        blockingReceive: true,
        inboundQueue: [
            new AsyncInboundMessage(payload: ['status' => 'rejected', 'reason' => 'expired_id']),
        ],
    );

    $asyncApi = AsyncApiProtocol::make()
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($transport));

    $result = Runner::make()
        ->withExecutor($asyncApi->executor())
        ->run($doc, 'decisionFlow');

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->outputs)->toBe(['rejectionReason' => 'expired_id'])
        ->and($transport->sent)->toHaveCount(1)
        ->and($transport->sent[0]->target->channelAddress)->toBe('kyc/rejected')
        ->and($transport->sent[0]->envelope->payload)->toBe(['reason' => 'expired_id']);
});

it('preserves scalar plain-text payloads on blocking receive through Runner::run()', function (): void {
    $yaml = <<<'YAML'
        arazzo: "1.1.0"
        info:
          title: Ping Pong MQTT
          version: "1.0"
        sourceDescriptions: []
        workflows:
          - workflowId: pingPong
            steps:
              - stepId: awaitPong
                action: receive
                channelPath: mqtt://broker.example.com:1883/health/pong
                timeout: 1500
                successCriteria:
                  - condition: "$message.payload == 'PONG'"
                outputs:
                  reply: "$message.payload"
            outputs:
              reply: "$steps.awaitPong.outputs.reply"
        YAML;

    $doc = Document::make()->loadFromYaml($yaml);
    $transport = new ScriptedBrokerTransport(
        ['mqtt'],
        blockingReceive: true,
        inboundQueue: [new AsyncInboundMessage(payload: 'PONG', contentType: 'text/plain')],
    );

    $asyncApi = AsyncApiProtocol::make()
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($transport));

    $result = Runner::make()
        ->withExecutor($asyncApi->executor())
        ->run($doc, 'pingPong');

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->outputs)->toBe(['reply' => 'PONG']);
});

it('resolves operation once per channel resolution and excludes ParameterIn::Path from outbound query', function (): void {
    [$doc, $innerSources] = onboardingAsyncDoc();
    $countingSources = new class($innerSources) implements SourceResolverInterface
    {
        public int $resolveCalls = 0;

        public function __construct(private readonly SourceResolverInterface $inner) {}

        public function resolve(SourceDescription $source, string $basePath): SourceDocument
        {
            $this->resolveCalls++;

            return $this->inner->resolve($source, $basePath);
        }
    };

    $transport = new ScriptedBrokerTransport(['mqtt'], blockingReceive: false);
    $executor = AsyncApiProtocol::make($countingSources)
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($transport))
        ->executor();

    $sendStep = new Step(
        'sendScopedParams',
        null,
        StepTarget::async('send', '{$sourceDescriptions.broker.url}#/channels/customerOnboarded'),
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('customerId', ParameterIn::Path, '$inputs.customerId'),
                new Parameter('qos', ParameterIn::Query, '1'),
                new Parameter('x-trace', ParameterIn::Header, 'trace-9'),
            ],
        ),
    );

    $executor->execute(
        $sendStep,
        new WorkflowContext('def-1', ['customerId' => 'c-77'], [], [], 'wf-1', 'exec-1'),
        $doc,
        'exec-1',
    );

    expect($countingSources->resolveCalls)->toBe(1)
        ->and($transport->sent[0]->target->channelAddress)->toBe('onboarding/c-77/onboarded')
        ->and($transport->sent[0]->envelope->query)->toBe(['qos' => '1'])
        ->and($transport->sent[0]->envelope->headers)->toBe(['x-trace' => 'trace-9']);
});

it('covers executor with* modifiers, non-authority brokerUri fallback, inbound selector/jsonpath outputs, and empty-protocol guard', function (): void {
    [$doc, $sources] = onboardingAsyncDoc();
    $correlations = new RecordingCorrelations();
    $mqttTransport = new ScriptedBrokerTransport(['mqtt'], blockingReceive: true, inboundQueue: [new AsyncInboundMessage(['taxId' => 'TX-1'])]);

    // 1. AsyncApiStepExecutor::withPolicy(), withCorrelations(), withTransports()
    $baseExecutor = new AsyncApiStepExecutor(
        AsyncTransportRegistry::empty(),
        Expression::make(),
        new AsyncApiChannelResolver(AsyncApiOperationResolver::make($sources)),
    );
    $configured = $baseExecutor
        ->withPolicy(AsyncApiPolicy::default()->withAllowBlockingReceive(false))
        ->withCorrelations($correlations)
        ->withTransports(AsyncTransportRegistry::empty()->withTransport($mqttTransport));

    $noCorrStep = new Step(
        'waitMqtt',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.broker.url}#/channels/detailsSupplied'),
        new StepFlow(),
        new StepIo(parameters: [new Parameter('customerId', ParameterIn::Path, 'cust-1')]),
    );
    // Disabling allowBlocking while pendingCorrelations is null triggers blockingReceiveDisabled.
    expect(fn () => $configured->withCorrelations(null)->execute($noCorrStep, new WorkflowContext('d'), $doc, 'e1'))
        ->toThrow(AsyncApiStepException::class);

    // 2. AsyncApiChannelResolver::resolveBrokerUri() non-authority fallback
    $nonAuthSource = new SourceDocument(
        'localBroker',
        SourceType::Asyncapi,
        'https://specs.test/local.yaml',
        [
            'asyncapi' => '3.0.0',
            'servers' => [
                'local' => ['host' => 'broker-host-only', 'protocol' => 'mqtt'],
            ],
            'channels' => [
                'events' => ['address' => 'events/raw'],
            ],
        ],
    );
    $nonAuthResolver = new class(AsyncApiOperationResolver::make(Sources::make()->withDocument($nonAuthSource))) extends AsyncApiOperationResolver
    {
        public function __construct(private readonly AsyncApiOperationResolver $delegate)
        {
            parent::__construct(Sources::make());
        }

        public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
        {
            $resolved = $this->delegate->resolve($step, $document);

            return new ResolvedOperation(
                $resolved->source,
                new NormalizedOpenApiOperation(
                    path: $resolved->normalized->path,
                    method: $resolved->normalized->method,
                    resolvedServerUrl: 'relative-broker-token',
                    pathParameters: [],
                    queryParameters: [],
                    headerParameters: [],
                    cookieParameters: [],
                    requestBodies: [],
                    responses: [],
                ),
                operationName: $resolved->operationName,
            );
        }
    };
    $nonAuthDoc = new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [new SourceDescription('localBroker', 'https://specs.test/local.yaml', SourceType::Asyncapi)],
        [],
        new Components([], [], [], []),
        [],
        null,
        SpecVersion::V1_1,
    );
    $target = (new AsyncApiChannelResolver($nonAuthResolver))->resolve(
        new Step('s', null, StepTarget::async('send', '{$sourceDescriptions.localBroker.url}#/channels/events'), new StepFlow(), new StepIo()),
        new WorkflowContext('d'),
        $nonAuthDoc,
        null,
    );
    expect($target->brokerUri)->toBe('relative-broker-token');

    // 3. AsyncApiInboundEvaluator::evaluateOutput() Selector and $. JSONPath branches
    $evaluator = new AsyncApiInboundEvaluator(Expression::make());
    $selectorStep = new Step(
        'extractBoth',
        null,
        StepTarget::async('receive', 'mqtt://broker.example.com:1883/events'),
        new StepFlow(),
        new StepIo(
            outputs: [
                'viaSelector' => new Selector(null, '$.taxId', ExpressionType::JsonPath),
                'viaJsonPathExpr' => new SpecExpression('$.customer'),
            ],
        ),
    );
    $evalOutcome = $evaluator->toOutcome(
        $selectorStep,
        new WorkflowContext('d'),
        $doc,
        'mqtt://broker.example.com:1883/events',
        new AsyncInboundMessage(['taxId' => 'TX-55', 'customer' => 'acme']),
    );
    expect($evalOutcome->outputs)->toBe([
        'viaSelector' => 'TX-55',
        'viaJsonPathExpr' => 'acme',
    ]);

    // 4. AsyncApiStepDispatcher::dispatchSend() empty-protocol guard
    $dispatcher = new AsyncApiStepDispatcher(AsyncTransportRegistry::empty(), Expression::make());
    $emptyProtoTarget = new AsyncChannelTarget(protocol: '', targetUrl: 'relative/channel', channelAddress: 'relative/channel');
    $sendStep = new Step('s', null, StepTarget::async('send', 'relative/channel'), new StepFlow(), new StepIo());
    expect(fn () => $dispatcher->dispatchSend($sendStep, new WorkflowContext('d'), $doc, $emptyProtoTarget))
        ->toThrow(ExecutionException::class);
});
