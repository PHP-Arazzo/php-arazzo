<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\GraphQlOperation;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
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

it('resolves every $sourceDescriptions.* spelling to its source policy in a multi-source document', function (Step $step, ?string $expectedSource): void {
    $resolver = new SourcePolicyResolver();

    $billing = new SourceDescription('billing', 'https://billing.example/openapi.yaml', SourceType::Openapi);
    $billingV2 = new SourceDescription('billing-v2', 'https://billing-v2.example/openapi.yaml', SourceType::Openapi);
    $authApi = new SourceDescription('auth_api', 'https://auth.example/openapi.yaml', SourceType::Openapi);
    $rpc = new SourceDescription('rpc', 'calculator.proto', SourceType::Protobuf);
    $events = new SourceDescription('events', 'https://events.example/asyncapi.yaml', SourceType::Asyncapi);
    $wsdl = new SourceDescription('wsdl', 'https://soap.example/service.wsdl', SourceType::Wsdl);
    $gql = new SourceDescription('gql', 'https://gql.example/schema.graphql', SourceType::Graphql);

    $document = new ArazzoDocument(
        '1.2.0',
        new Info('Multi', null, null, '1'),
        [$billing, $billingV2, $authApi, $rpc, $events, $wsdl, $gql],
        [],
        new Components([], [], [], []),
        [],
    );

    $policies = [
        'billing' => SourcePolicy::default()->withServer('https://billing.example'),
        'billing-v2' => SourcePolicy::default()->withServer('https://billing-v2.example'),
        'auth_api' => SourcePolicy::default()->withServer('https://auth.example'),
        'rpc' => SourcePolicy::default()->withServer('https://rpc.example/CalculatorService/Add'),
        'events' => SourcePolicy::default()->withServer('https://events.example'),
        'wsdl' => SourcePolicy::default()->withServer('https://soap.example'),
        'gql' => SourcePolicy::default()->withServer('https://gql.example/graphql'),
    ];

    $policy = ExecutionPolicy::default()
        ->withSourcePolicy('billing', $policies['billing'])
        ->withSourcePolicy('billing-v2', $policies['billing-v2'])
        ->withSourcePolicy('auth_api', $policies['auth_api'])
        ->withSourcePolicy('rpc', $policies['rpc'])
        ->withSourcePolicy('events', $policies['events'])
        ->withSourcePolicy('wsdl', $policies['wsdl'])
        ->withSourcePolicy('gql', $policies['gql']);

    $expected = $expectedSource !== null ? $policies[$expectedSource] : null;

    expect($resolver->resolveForStep($step, $document, $policy))->toBe($expected);
})->with([
    'bare operationId' => [
        StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.billing.createCharge'),
        'billing',
    ],
    'bare operationPath' => [
        StepFactory::http('s2', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.billing.url#/paths/~1charges/post'),
        'billing',
    ],
    'bare operationPath with path parameter' => [
        StepFactory::http('s2b', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.billing.paths./pets/{petId}.get'),
        'billing',
    ],
    'braced operationPath' => [
        StepFactory::http('s3', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url}#/paths/~1charges/post'),
        'billing',
    ],
    'braced operationPath with path-parameter fragment' => [
        StepFactory::http('s3b', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url}#/paths/~1pets~1{petId}/get'),
        'billing',
    ],
    'braced operationId URL form' => [
        StepFactory::http('s3c', null, new StepFlow(), new StepIo(), operationId: '{$sourceDescriptions.billing.url}#createCharge'),
        'billing',
    ],
    'braced without prop segment' => [
        StepFactory::http('s3d', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing}#/paths/~1charges/post'),
        'billing',
    ],
    'legacy dollar-brace operationPath' => [
        StepFactory::http('s4', null, new StepFlow(), new StepIo(), operationPath: '${sourceDescriptions.billing.url}#/paths/~1charges/post'),
        'billing',
    ],
    'hyphenated source name' => [
        StepFactory::http('s5', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.billing-v2.createCharge'),
        'billing-v2',
    ],
    'underscored source name' => [
        StepFactory::http('s6', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.auth_api.url#/paths/~1charges/post'),
        'auth_api',
    ],
    'braced rpcMethod' => [
        StepFactory::rpc('s7', null, new StepFlow(), new StepIo(), '{$sourceDescriptions.rpc.CalculatorService/Add}', RpcProtocol::Twirp),
        'rpc',
    ],
    'braced channelPath' => [
        StepFactory::async('s8', null, new StepFlow(), new StepIo(), 'send', '{$sourceDescriptions.events.channels.orders}'),
        'events',
    ],
    'braced wsdl operationName' => [
        StepFactory::wsdl('s9', null, new StepFlow(), new StepIo(), '{$sourceDescriptions.wsdl.CreateCharge}'),
        'wsdl',
    ],
    'braced graphqlOperation without prop' => [
        StepFactory::graphql('s10', null, new StepFlow(), new StepIo(), new GraphQlOperation('{$sourceDescriptions.gql}', 'query { charges { id } }')),
        'gql',
    ],
    'legacy dollar-brace graphqlOperation without prop' => [
        StepFactory::graphql('s11', null, new StepFlow(), new StepIo(), new GraphQlOperation('${sourceDescriptions.gql}', 'query { charges { id } }')),
        'gql',
    ],
    'unknown source returns null' => [
        StepFactory::http('s12', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.unknown.url}#/paths/~1charges/post'),
        null,
    ],
    'unclosed braced {$ returns null' => [
        StepFactory::http('s13', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url'),
        null,
    ],
    'unclosed legacy ${ returns null' => [
        StepFactory::http('s14', null, new StepFlow(), new StepIo(), operationPath: '${sourceDescriptions.billing.url'),
        null,
    ],
    'unclosed braced before path-parameter fragment returns null' => [
        StepFactory::http('s15', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url#/paths/~1pets~1{petId}/get'),
        null,
    ],
    'bare with trailing brace returns null' => [
        StepFactory::http('s16', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.billing.url}'),
        null,
    ],
    'bare with trailing brace before fragment returns null' => [
        StepFactory::http('s17', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.billing.url}#/paths/~1charges/post'),
        null,
    ],
    'double closing brace returns null' => [
        StepFactory::http('s18', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url}}'),
        null,
    ],
    'empty source name braced returns null' => [
        StepFactory::http('s19', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions..url}#/paths/~1charges/post'),
        null,
    ],
    'empty source name bare returns null' => [
        StepFactory::http('s20', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions..createCharge'),
        null,
    ],
]);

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

it('short-circuits malformed or unknown explicit $sourceDescriptions references to null in a single-source document', function (Step $step): void {
    $resolver = new SourcePolicyResolver();

    $billing = new SourceDescription('billing', 'https://billing.example/openapi.yaml', SourceType::Openapi);
    $document = new ArazzoDocument(
        '1.1.0',
        new Info('Single', null, null, '1'),
        [$billing],
        [],
        new Components([], [], [], []),
        [],
    );

    $billingPolicy = SourcePolicy::default()->withServer('https://billing.example');
    $policy = ExecutionPolicy::default()->withSourcePolicy('billing', $billingPolicy);

    expect($resolver->resolveForStep($step, $document, $policy))->toBeNull();
})->with([
    'unknown braced source' => [
        StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.other.url}#/paths/~1charges/post'),
    ],
    'unknown legacy dollar-brace source' => [
        StepFactory::http('s2', null, new StepFlow(), new StepIo(), operationPath: '${sourceDescriptions.other.url}#/paths/~1charges/post'),
    ],
    'empty source name braced' => [
        StepFactory::http('s3', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions..url}#/paths/~1charges/post'),
    ],
    'empty source name bare' => [
        StepFactory::http('s4', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions..createCharge'),
    ],
    'unclosed braced {$' => [
        StepFactory::http('s5', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url'),
    ],
    'unclosed legacy ${' => [
        StepFactory::http('s6', null, new StepFlow(), new StepIo(), operationPath: '${sourceDescriptions.billing.url'),
    ],
    'unclosed braced before path-parameter fragment' => [
        StepFactory::http('s7', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url#/paths/~1pets~1{petId}/get'),
    ],
    'bare with trailing brace' => [
        StepFactory::http('s8', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.billing.url}'),
    ],
    'bare with trailing brace before fragment' => [
        StepFactory::http('s9', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.billing.url}#/paths/~1charges/post'),
    ],
    'double closing brace' => [
        StepFactory::http('s10', null, new StepFlow(), new StepIo(), operationPath: '{$sourceDescriptions.billing.url}}'),
    ],
]);
