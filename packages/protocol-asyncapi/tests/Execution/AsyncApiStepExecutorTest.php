<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\AsyncApi\Execution;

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
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\AsyncApi\AsyncApiProtocol;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\AsyncApi\Plugins\Protocol\AsyncApiProtocolExtension;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;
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

    // 3. Unmet criteria yields typed CriteriaException failure.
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
    $criteriaFail = $executor->execute($criteriaStep, $context, $doc, 'exec-1');
    expect($criteriaFail->isFailed())->toBeTrue()
        ->and($criteriaFail->failureCategory)->toBe('criteria');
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
