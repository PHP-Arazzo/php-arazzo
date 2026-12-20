<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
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
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcRequestBuilder;
use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoSourceNormalizer;
use Alama\Arazzo\Protocol\Rpc\Protocol\ProtobufOperationResolver;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\RequestInterface;

class RpcBuilderMockEngine extends TestExpression
{
    public function evaluate(SpecExpression $expression, EvaluationContext $context): mixed
    {
        return $expression->raw;
    }
}

/**
 * @return list<array{name: string, type: string, number: int, repeated: bool}>
 */
function rpcBuilderAddFields(): array
{
    return [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'b', 'type' => 'int32', 'number' => 2, 'repeated' => false],
    ];
}

function rpcBuilderResolvedOperation(
    RpcProtocol $protocol = RpcProtocol::Grpc,
    array $requestFields = [],
    string $serverUrl = 'http://localhost:9090',
): ResolvedOperation {
    return new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf),
        normalized: new NormalizedOpenApiOperation(
            path: 'CalculatorService/Add',
            method: 'POST',
            resolvedServerUrl: $serverUrl,
            requestBodies: ['application/protobuf' => [
                'requestFields' => $requestFields,
                'responseFields' => [],
            ]],
        ),
        rpcProtocol: $protocol,
    );
}

function rpcBuilder(): RpcRequestBuilder
{
    $psr17 = new HttpFactory();

    return new RpcRequestBuilder(
        requestFactory: $psr17,
        streamFactory: $psr17,
        expression: new RpcBuilderMockEngine(),
        codec: new RpcMessageCodec(),
    );
}

function rpcBuilderStep(array $parameters = []): Step
{
    return new Step('add', null, StepTarget::rpc('$sourceDescriptions.calculator.CalculatorService/Add', RpcProtocol::Grpc), new StepFlow(), new StepIo(parameters: $parameters));
}

function rpcBuilderContext(): WorkflowContext
{
    return new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');
}

function rpcBuilderDocument(): ArazzoDocument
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

/**
 * @return array{0: RequestInterface}
 */
function rpcBuilderBuild(array $parameters, RpcProtocol $protocol = RpcProtocol::Grpc, string $serverUrl = 'http://localhost:9090', ?array $fields = null): array
{
    $request = rpcBuilder()->build(
        rpcBuilderStep($parameters),
        rpcBuilderContext(),
        rpcBuilderDocument(),
        rpcBuilderResolvedOperation($protocol, $fields ?? rpcBuilderAddFields(), $serverUrl),
    );

    return [$request];
}

it('uses the canonical Content-Type for every wire variant', function (): void {
    expect(rpcBuilderBuild([], RpcProtocol::Grpc)[0]->getHeaderLine('Content-Type'))->toBe('application/grpc');
    expect(rpcBuilderBuild([], RpcProtocol::GrpcWeb)[0]->getHeaderLine('Content-Type'))->toBe('application/grpc-web+proto');
    expect(rpcBuilderBuild([], RpcProtocol::Twirp)[0]->getHeaderLine('Content-Type'))->toBe('application/protobuf');
    expect(rpcBuilderBuild([], RpcProtocol::Connect)[0]->getHeaderLine('Content-Type'))->toBe('application/connect+proto');
});

it('frames grpc/grpc-web bodies and sends raw protobuf for twirp/connect', function (): void {
    $parameters = [new Parameter('a', null, 5), new Parameter('b', null, 3)];

    expect((string) rpcBuilderBuild($parameters, RpcProtocol::Grpc)[0]->getBody())->toBe("\x00\x00\x00\x00\x04\x08\x05\x10\x03");
    expect((string) rpcBuilderBuild($parameters, RpcProtocol::GrpcWeb)[0]->getBody())->toBe("\x00\x00\x00\x00\x04\x08\x05\x10\x03");
    expect((string) rpcBuilderBuild($parameters, RpcProtocol::Twirp)[0]->getBody())->toBe("\x08\x05\x10\x03");
    expect((string) rpcBuilderBuild($parameters, RpcProtocol::Connect)[0]->getBody())->toBe("\x08\x05\x10\x03");
});

test('it_ignores_step_parameter_endpoint_overrides', function (): void {
    [$injectedEndpoint] = rpcBuilderBuild(
        [
            new Parameter('endpoint', null, 'http://169.254.169.254/rpc'),
            new Parameter('a', null, 5),
            new Parameter('b', null, 3),
        ],
        serverUrl: 'https://rpc.example.com/demo.calculator.CalculatorService/Add',
    );
    expect((string) $injectedEndpoint->getUri())->toBe('https://rpc.example.com/demo.calculator.CalculatorService/Add');

    [$injectedUrl] = rpcBuilderBuild(
        [
            new Parameter('url', null, 'http://169.254.169.254/latest/meta-data/'),
            new Parameter('a', null, 5),
            new Parameter('b', null, 3),
        ],
        serverUrl: 'https://rpc.example.com/demo.calculator.CalculatorService/Add',
    );
    expect((string) $injectedUrl->getUri())->toBe('https://rpc.example.com/demo.calculator.CalculatorService/Add');

    $policyContext = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://policy.example.com/demo.calculator.CalculatorService/Add'),
    );
    $policyRequest = rpcBuilder()->build(
        rpcBuilderStep([
            new Parameter('url', null, 'http://169.254.169.254/url'),
            new Parameter('endpoint', null, 'http://169.254.169.254/endpoint'),
            new Parameter('a', null, 5),
            new Parameter('b', null, 3),
        ]),
        $policyContext,
        rpcBuilderDocument(),
        rpcBuilderResolvedOperation(
            RpcProtocol::Grpc,
            rpcBuilderAddFields(),
            'https://rpc.example.com/demo.calculator.CalculatorService/Add',
        ),
    );
    expect((string) $policyRequest->getUri())->toBe('https://policy.example.com/demo.calculator.CalculatorService/Add');

    // SourcePolicy serverVariables are substituted cleanly when configured on the explicit server target.
    $templatedContext = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()
            ->withServer('https://{env}.rpc.example.com/demo.calculator.CalculatorService/Add')
            ->withServerVariables(['env' => 'staging']),
    );
    $templatedRequest = rpcBuilder()->build(
        rpcBuilderStep([new Parameter('endpoint', null, 'http://169.254.169.254/rpc')]),
        $templatedContext,
        rpcBuilderDocument(),
        rpcBuilderResolvedOperation(RpcProtocol::Grpc, rpcBuilderAddFields(), ''),
    );
    expect((string) $templatedRequest->getUri())->toBe('https://staging.rpc.example.com/demo.calculator.CalculatorService/Add');
});

it('routes in:metadata parameters to request headers and keeps them out of the body', function (): void {
    [$request] = rpcBuilderBuild([
        new Parameter('authorization', ParameterIn::Metadata, 'Bearer xyz'),
        new Parameter('trace-id', ParameterIn::Metadata, 't-1'),
        new Parameter('a', null, 5),
        new Parameter('b', null, 3),
    ]);

    expect($request->getHeaderLine('authorization'))->toBe('Bearer xyz');
    expect($request->getHeaderLine('trace-id'))->toBe('t-1');
    expect((string) $request->getBody())->toBe("\x00\x00\x00\x00\x04\x08\x05\x10\x03");
});

it('throws when the resolved step has no rpcProtocol, naming the four variants', function (): void {
    $resolved = rpcBuilderResolvedOperation(RpcProtocol::Grpc);

    rpcBuilder()->build(
        rpcBuilderStep(),
        rpcBuilderContext(),
        rpcBuilderDocument(),
        new ResolvedOperation(source: $resolved->source, normalized: $resolved->normalized, rpcProtocol: null),
    );
})->throws(ExecutionException::class, 'grpc');

it('throws when the operation declares no application/protobuf body', function (): void {
    $resolved = rpcBuilderResolvedOperation(RpcProtocol::Grpc, [], 'http://localhost:9090');

    rpcBuilder()->build(
        rpcBuilderStep(),
        rpcBuilderContext(),
        rpcBuilderDocument(),
        new ResolvedOperation(
            source: $resolved->source,
            normalized: new NormalizedOpenApiOperation(
                path: 'CalculatorService/Add',
                method: 'POST',
                resolvedServerUrl: 'http://localhost:9090',
            ),
            rpcProtocol: RpcProtocol::Grpc,
        ),
    );
})->throws(ExecutionException::class, 'application/protobuf');

it('throws when no endpoint can be resolved', function (): void {
    $resolved = rpcBuilderResolvedOperation(RpcProtocol::Grpc, rpcBuilderAddFields(), '');

    rpcBuilder()->build(
        rpcBuilderStep(),
        rpcBuilderContext(),
        rpcBuilderDocument(),
        $resolved,
    );
})->throws(ExecutionException::class, 'endpoint');

test('it_resolves_package_qualified_methods_and_appends_rpc_route_path', function (): void {
    $proto = <<<'PROTO'
    syntax = "proto3";

    package demo.v1;

    service Calculator {
      rpc Add (AddRequest) returns (AddResponse);
    }

    message AddRequest {
      int32 a = 1;
      int32 b = 2;
    }

    message AddResponse {
      int32 result = 1;
    }
    PROTO;

    $fetcher = new class($proto) implements SourceFetcherInterface
    {
        public function __construct(private readonly string $proto) {}

        public function fetch(string $urlOrPath, string $basePath = ''): string
        {
            return $this->proto;
        }
    };

    $resolver = new ProtobufOperationResolver($fetcher, new ProtoSourceNormalizer());
    $document = new ArazzoDocument(
        '1.2.0',
        new Info('Calc', null, null, '1.0'),
        [new SourceDescription('calc', 'mem://calc.proto', SourceType::Protobuf)],
        [],
        new Components([], [], [], []),
        [],
    );

    $grpcStep = new Step(
        'addGrpc',
        null,
        StepTarget::rpc('$sourceDescriptions.calc.demo.v1.Calculator/Add', RpcProtocol::Grpc),
        new StepFlow(),
        new StepIo(parameters: [new Parameter('a', null, 5), new Parameter('b', null, 3)]),
    );
    $resolved = $resolver->resolve($grpcStep, $document);

    expect($resolved->rpcMethod)->toBe('demo.v1.Calculator/Add');

    $context = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://rpc.example.com'),
    );

    $grpcRequest = rpcBuilder()->build($grpcStep, $context, $document, $resolved);
    expect((string) $grpcRequest->getUri())->toBe('https://rpc.example.com/demo.v1.Calculator/Add');

    // Trailing slash on server base URL does not create double slashes.
    $trailingSlashContext = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://rpc.example.com/'),
    );
    expect((string) rpcBuilder()->build($grpcStep, $trailingSlashContext, $document, $resolved)->getUri())
        ->toBe('https://rpc.example.com/demo.v1.Calculator/Add');

    // Base path prefix is preserved ahead of the RPC route.
    $prefixedContext = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://rpc.example.com/gateway'),
    );
    expect((string) rpcBuilder()->build($grpcStep, $prefixedContext, $document, $resolved)->getUri())
        ->toBe('https://rpc.example.com/gateway/demo.v1.Calculator/Add');

    // Does not double-append when endpoint URL already includes the method route.
    $alreadyQualifiedContext = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://rpc.example.com/demo.v1.Calculator/Add'),
    );
    expect((string) rpcBuilder()->build($grpcStep, $alreadyQualifiedContext, $document, $resolved)->getUri())
        ->toBe('https://rpc.example.com/demo.v1.Calculator/Add');

    // Twirp appends /twirp/<pkg>.<Service>/<Method>, without double-appending /twirp.
    $twirpStep = new Step(
        'addTwirp',
        null,
        StepTarget::rpc('$sourceDescriptions.calc.Calculator/Add', RpcProtocol::Twirp),
        new StepFlow(),
        new StepIo(),
    );
    $twirpResolved = $resolver->resolve($twirpStep, $document);
    expect($twirpResolved->rpcMethod)->toBe('demo.v1.Calculator/Add')
        ->and((string) rpcBuilder()->build($twirpStep, $context, $document, $twirpResolved)->getUri())
        ->toBe('https://rpc.example.com/twirp/demo.v1.Calculator/Add');

    $twirpPrefixedContext = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://rpc.example.com/twirp'),
    );
    expect((string) rpcBuilder()->build($twirpStep, $twirpPrefixedContext, $document, $twirpResolved)->getUri())
        ->toBe('https://rpc.example.com/twirp/demo.v1.Calculator/Add');

    $twirpFullContext = rpcBuilderContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('https://rpc.example.com/twirp/demo.v1.Calculator/Add'),
    );
    expect((string) rpcBuilder()->build($twirpStep, $twirpFullContext, $document, $twirpResolved)->getUri())
        ->toBe('https://rpc.example.com/twirp/demo.v1.Calculator/Add');

    // Package-less service appends /<Service>/<Method> (and /twirp/<Service>/<Method> for Twirp).
    $noPkgOp = rpcBuilderResolvedOperation(RpcProtocol::Grpc, rpcBuilderAddFields(), 'https://rpc.example.com');
    expect((string) rpcBuilder()->build(rpcBuilderStep(), rpcBuilderContext(), rpcBuilderDocument(), $noPkgOp)->getUri())
        ->toBe('https://rpc.example.com/CalculatorService/Add');

    $noPkgTwirp = rpcBuilderResolvedOperation(RpcProtocol::Twirp, rpcBuilderAddFields(), 'https://rpc.example.com');
    expect((string) rpcBuilder()->build(rpcBuilderStep(), rpcBuilderContext(), rpcBuilderDocument(), $noPkgTwirp)->getUri())
        ->toBe('https://rpc.example.com/twirp/CalculatorService/Add');
});

it('encodes requestBody.payload with payload replacements and merges non-metadata parameters', function (): void {
    $psr17 = new HttpFactory();
    $builder = new RpcRequestBuilder(
        requestFactory: $psr17,
        streamFactory: $psr17,
        expression: Expression::make(),
        codec: new RpcMessageCodec(),
    );

    $step = new Step(
        'addPayload',
        null,
        StepTarget::rpc('$sourceDescriptions.calculator.CalculatorService/Add', RpcProtocol::Twirp),
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('x-trace', ParameterIn::Metadata, 'trace-1'),
                new Parameter('a', null, 1),
            ],
            requestBody: new RequestBody(
                contentType: 'application/protobuf',
                payload: ['a' => 10, 'b' => 2],
                replacements: [new PayloadReplacement('/b', '$inputs.overrideB')],
            ),
        ),
    );

    $context = new WorkflowContext('def_1', inputs: ['overrideB' => 7], workflowId: 'wf_1', executionId: 'exec_1');
    $resolved = rpcBuilderResolvedOperation(RpcProtocol::Twirp, rpcBuilderAddFields(), 'https://rpc.example');

    $request = $builder->build($step, $context, rpcBuilderDocument(), $resolved);
    $decoded = (new RpcMessageCodec())->decodeBinary(rpcBuilderAddFields(), (string) $request->getBody());

    expect($request->getHeaderLine('x-trace'))->toBe('trace-1')
        ->and($decoded)->toBe(['a' => 10, 'b' => 7]);
});
