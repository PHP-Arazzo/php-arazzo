<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\AsyncApi\Resolver;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiResolutionException;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\AsyncApi\Resolver\AsyncApiOperationResolver;
use Alama\Arazzo\Sources\Sources;

it('preserves mqtt and mqtts server schemes and interpolates channel address parameters', function (): void {
    $sourceDesc = new SourceDescription('onboardingBroker', 'https://specs.test/onboarding.asyncapi.yaml', SourceType::Asyncapi);
    $doc = new ArazzoDocument('1.0.0', new Info('Onboarding', null, null, '1.0'), [$sourceDesc], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);

    $sourceDoc = new SourceDocument(
        'onboardingBroker',
        SourceType::Asyncapi,
        'https://specs.test/onboarding.asyncapi.yaml',
        [
            'asyncapi' => '3.0.0',
            'servers' => [
                'mosquitto' => [
                    'host' => 'broker.example.com:1883',
                    'protocol' => 'mqtt',
                ],
                'secureBroker' => [
                    'host' => 'tls.broker.example.com:8883',
                    'protocol' => 'mqtts',
                ],
            ],
            'channels' => [
                'detailsSupplied' => [
                    'address' => 'onboarding/{customerId}/details-supplied',
                    'servers' => [
                        ['$ref' => '#/servers/mosquitto'],
                    ],
                ],
                'taxVerified' => [
                    'address' => 'onboarding/{customerId}/tax-verified',
                    'servers' => [
                        ['$ref' => '#/servers/secureBroker'],
                    ],
                ],
            ],
        ],
    );

    $resolver = AsyncApiOperationResolver::make(Sources::make()->withDocument($sourceDoc), expression: Expression::make());
    $context = new WorkflowContext('def1', ['cust' => 'cust-99'], [], [], 'wf1', 'exec1');

    $mqttStep = new Step(
        'awaitDetails',
        null,
        StepTarget::async('receive', '{$sourceDescriptions.onboardingBroker.url}#/channels/detailsSupplied'),
        new StepFlow(),
        new StepIo(parameters: [new Parameter('customerId', ParameterIn::Path, '$inputs.cust')]),
    );

    $mqttsStep = new Step(
        'awaitTax',
        null,
        StepTarget::async('receive', '$sourceDescriptions.onboardingBroker.taxVerified'),
        new StepFlow(),
        new StepIo(parameters: [new Parameter('customerId', ParameterIn::Path, '$inputs.cust')]),
    );

    expect($resolver->resolveTargetUrl($mqttStep, $context, $doc))
        ->toBe('mqtt://broker.example.com:1883/onboarding/cust-99/details-supplied')
        ->and($resolver->resolveTargetUrl($mqttsStep, $context, $doc))
        ->toBe('mqtts://tls.broker.example.com:8883/onboarding/cust-99/tax-verified');
});

it('resolves direct mqtt URIs and rejects missing channels or sources', function (): void {
    $doc = new ArazzoDocument('1.0.0', new Info('Test', null, null, '1.0'), [], [], new Components([], [], [], []), [], null, SpecVersion::V1_1);
    $resolver = AsyncApiOperationResolver::make();

    $directMqtt = new Step('s1', null, StepTarget::async('send', 'mqtt://broker.local:1883/events/{id}'), new StepFlow(), new StepIo(parameters: [new Parameter('id', ParameterIn::Path, '42')]));
    expect($resolver->resolveTargetUrl($directMqtt, new WorkflowContext('d'), $doc))
        ->toBe('mqtt://broker.local:1883/events/42');

    $missingPath = new Step('s2', null, new StepTarget(action: 'receive'), new StepFlow(), new StepIo());
    expect(fn () => $resolver->resolve($missingPath, $doc))->toThrow(AsyncApiStepException::class);

    $missingSource = new Step('s3', null, StepTarget::async('send', '{$sourceDescriptions.unknown.url}#/channels/ch'), new StepFlow(), new StepIo());
    expect(fn () => $resolver->resolve($missingSource, $doc))->toThrow(AsyncApiResolutionException::class);
});
