<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Runner\Execution\SourcePolicyResolver;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;

it('resolves the billing SourcePolicy for a braced {$sourceDescriptions.billing.url} operationPath', function (): void {
    $resolver = new SourcePolicyResolver();

    $billing = new SourceDescription('billing', 'https://billing.example/openapi.yaml', SourceType::Openapi);
    $payments = new SourceDescription('payments', 'https://payments.example/openapi.yaml', SourceType::Openapi);

    $document = new ArazzoDocument(
        '1.1.0',
        new Info('Multi', null, null, '1'),
        [$billing, $payments],
        [],
        new Components([], [], [], []),
        [],
    );

    $billingPolicy = SourcePolicy::default()->withServer('https://billing.example');
    $paymentsPolicy = SourcePolicy::default()->withServer('https://payments.example');

    $policy = ExecutionPolicy::default()
        ->withSourcePolicy('billing', $billingPolicy)
        ->withSourcePolicy('payments', $paymentsPolicy);

    $step = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url}#/paths/~1charges/post');

    expect($resolver->resolveForStep($step, $document, $policy))->toBe($billingPolicy);
});

it('resolves every $sourceDescriptions.* spelling to its source policy in a multi-source document', function (): void {
    $resolver = new SourcePolicyResolver();

    $billing = new SourceDescription('billing', 'https://billing.example/openapi.yaml', SourceType::Openapi);
    $billingV2 = new SourceDescription('billing-v2', 'https://billing-v2.example/openapi.yaml', SourceType::Openapi);
    $authApi = new SourceDescription('auth_api', 'https://auth.example/openapi.yaml', SourceType::Openapi);
    $rpc = new SourceDescription('rpc', 'calculator.proto', SourceType::Protobuf);
    $events = new SourceDescription('events', 'https://events.example/asyncapi.yaml', SourceType::Asyncapi);

    $document = new ArazzoDocument(
        '1.2.0',
        new Info('Multi', null, null, '1'),
        [$billing, $billingV2, $authApi, $rpc, $events],
        [],
        new Components([], [], [], []),
        [],
    );

    $billingPolicy = SourcePolicy::default()->withServer('https://billing.example');
    $billingV2Policy = SourcePolicy::default()->withServer('https://billing-v2.example');
    $authApiPolicy = SourcePolicy::default()->withServer('https://auth.example');
    $rpcPolicy = SourcePolicy::default()->withServer('https://rpc.example/CalculatorService/Add');
    $eventsPolicy = SourcePolicy::default()->withServer('https://events.example');

    $policy = ExecutionPolicy::default()
        ->withSourcePolicy('billing', $billingPolicy)
        ->withSourcePolicy('billing-v2', $billingV2Policy)
        ->withSourcePolicy('auth_api', $authApiPolicy)
        ->withSourcePolicy('rpc', $rpcPolicy)
        ->withSourcePolicy('events', $eventsPolicy);

    $cases = [
        'bare operationId' => [
            StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.billing.createCharge'),
            $billingPolicy,
        ],
        'bare operationPath' => [
            StepFactory::http('s2', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.billing.url#/paths/~1charges/post'),
            $billingPolicy,
        ],
        'braced operationPath' => [
            StepFactory::http('s3', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url}#/paths/~1charges/post'),
            $billingPolicy,
        ],
        'legacy dollar-brace operationPath' => [
            StepFactory::http('s4', null, new StepFlow(), new StepIo(), operationPath: '${sourceDescriptions.billing.url}#/paths/~1charges/post'),
            $billingPolicy,
        ],
        'hyphenated source name' => [
            StepFactory::http('s5', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.billing-v2.createCharge'),
            $billingV2Policy,
        ],
        'underscored source name' => [
            StepFactory::http('s6', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.auth_api.url#/paths/~1charges/post'),
            $authApiPolicy,
        ],
        'braced rpcMethod' => [
            StepFactory::rpc('s7', null, new StepFlow(), new StepIo(), '{$sourceDescriptions.rpc.CalculatorService/Add}', RpcProtocol::Twirp),
            $rpcPolicy,
        ],
        'braced channelPath' => [
            StepFactory::async('s8', null, new StepFlow(), new StepIo(), 'send', '{$sourceDescriptions.events.channels.orders}'),
            $eventsPolicy,
        ],
        'unknown source returns null' => [
            StepFactory::http('s9', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.unknown.url}#/paths/~1charges/post'),
            null,
        ],
    ];

    foreach ($cases as [$step, $expected]) {
        expect($resolver->resolveForStep($step, $document, $policy))->toBe($expected);
    }
});

it('keeps single-source fallback for unqualified operationId and operationPath', function (): void {
    $resolver = new SourcePolicyResolver();

    $petstore = new SourceDescription('petstore', 'https://pet.example/openapi.yaml', SourceType::Openapi);
    $document = new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [$petstore],
        [],
        new Components([], [], [], []),
        [],
    );

    $petPolicy = SourcePolicy::default()->withServer('http://pet.local');
    $policy = ExecutionPolicy::default()->withSourcePolicy('petstore', $petPolicy);

    $unqualifiedId = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: 'getPet');
    $unqualifiedPath = StepFactory::http('s2', null, new StepFlow(), new StepIo(), operationPath: '/pets/{petId}');

    expect($resolver->resolveForStep($unqualifiedId, $document, $policy))->toBe($petPolicy)
        ->and($resolver->resolveForStep($unqualifiedPath, $document, $policy))->toBe($petPolicy);
});

it('returns null for unqualified references in multi-source documents instead of guessing', function (): void {
    $resolver = new SourcePolicyResolver();

    $billing = new SourceDescription('billing', 'https://billing.example/openapi.yaml', SourceType::Openapi);
    $payments = new SourceDescription('payments', 'https://payments.example/openapi.yaml', SourceType::Openapi);
    $document = new ArazzoDocument(
        '1.1.0',
        new Info('Multi', null, null, '1'),
        [$billing, $payments],
        [],
        new Components([], [], [], []),
        [],
    );

    $billingPolicy = SourcePolicy::default()->withServer('https://billing.example');
    $policy = ExecutionPolicy::default()->withSourcePolicy('billing', $billingPolicy);

    $unqualifiedStep = StepFactory::http('s', null, new StepFlow(), new StepIo(), operationId: 'getPet');

    expect($resolver->resolveForStep($unqualifiedStep, $document, $policy))->toBeNull();
});
