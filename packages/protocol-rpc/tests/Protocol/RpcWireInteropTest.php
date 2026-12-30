<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Protocol;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcFailureMapper;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcHostResolver;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcRequestBuilder;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\ProtobufOperationResolver;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransferMapper;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @return list<array{name: string, type: string, number: int, repeated: bool}>
 */
function interopRequestFields(): array
{
    return [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'b', 'type' => 'int32', 'number' => 2, 'repeated' => false],
    ];
}

/**
 * @return list<array{name: string, type: string, number: int, repeated: bool}>
 */
function interopResponseFields(): array
{
    return [
        ['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false],
    ];
}

function interopTrailerFrame(string $trailers): string
{
    return "\x80".pack('N', strlen($trailers)).$trailers;
}

function interopResolvedOperation(
    RpcProtocol $protocol,
    bool $requestStreaming = false,
    bool $responseStreaming = false,
): ResolvedOperation {
    return new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf),
        normalized: new NormalizedOpenApiOperation(
            path: 'demo.calculator.CalculatorService/Add',
            method: 'POST',
            resolvedServerUrl: 'https://rpc.example',
            requestBodies: ['application/protobuf' => [
                'package' => 'demo.calculator',
                'service' => 'CalculatorService',
                'method' => 'Add',
                'requestStreaming' => $requestStreaming,
                'responseStreaming' => $responseStreaming,
                'requestFields' => interopRequestFields(),
                'responseFields' => interopResponseFields(),
            ]],
        ),
        rpcProtocol: $protocol,
        rpcMethod: 'demo.calculator.CalculatorService/Add',
    );
}

function interopRequestBuilder(): RpcRequestBuilder
{
    $psr17 = new HttpFactory();

    return new RpcRequestBuilder(
        requestFactory: $psr17,
        streamFactory: $psr17,
        expression: new class() extends TestExpression
        {
            public function evaluate(SpecExpression $expression, EvaluationContext $context): mixed
            {
                return $expression->raw;
            }
        },
        codec: new RpcMessageCodec(),
    );
}

function interopDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        '1.2.0',
        new Info('Interop', null, null, '1.0'),
        [new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf)],
        [],
        new Components([], [], [], []),
        [],
    );
}

function interopStep(RpcProtocol $protocol, array $parameters = []): Step
{
    return new Step(
        'add',
        null,
        StepTarget::rpc('$sourceDescriptions.calculator.demo.calculator.CalculatorService/Add', $protocol),
        new StepFlow(),
        new StepIo(parameters: $parameters),
    );
}

function interopContext(): WorkflowContext
{
    return new WorkflowContext('def_interop', [], [], [], 'wf_interop', 'exec_interop');
}

function interopExecutor(ResolvedOperation $resolved, ResponseInterface $response, ?RequestInterface &$captured = null): RpcOperationExecutor
{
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

    $resolver = new class($resolved) extends ProtobufOperationResolver
    {
        public function __construct(private readonly ResolvedOperation $op) {}

        public function supportsStep(Step $step, ArazzoDocument $document): bool
        {
            return true;
        }

        public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
        {
            return $this->op;
        }
    };

    $client = new class($response, $captured) implements ClientInterface
    {
        public function __construct(
            private readonly ResponseInterface $response,
            private ?RequestInterface &$captured,
        ) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->captured = $request;

            return $this->response;
        }
    };

    return (new RpcOperationExecutor(
        operationResolver: $resolver,
        requestBuilder: interopRequestBuilder(),
        httpClient: $client,
        responseMapper: new RpcResponseTransferMapper(new RpcMessageCodec()),
        failureMapper: new RpcFailureMapper(),
    ))->withSafetyGuard(new RpcOutboundSafetyGuard(
        RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true),
        $publicResolver,
    ));
}

test('it_speaks_spec_compliant_connect_unary_protocol', function (): void {
    $codec = new RpcMessageCodec();
    $builder = interopRequestBuilder();
    $mapper = new RpcResponseTransferMapper($codec);

    // Unary Connect protobuf request: application/proto without 5-byte envelope framing.
    $unaryRequest = $builder->build(
        interopStep(RpcProtocol::Connect, [new Parameter('a', null, 5), new Parameter('b', null, 3)]),
        interopContext(),
        interopDocument(),
        interopResolvedOperation(RpcProtocol::Connect),
    );

    expect($unaryRequest->getHeaderLine('Content-Type'))->toBe('application/proto')
        ->and((string) $unaryRequest->getBody())->toBe($codec->encodeBinary(interopRequestFields(), ['a' => 5, 'b' => 3]));

    // Streaming Connect protobuf request: application/connect+proto with 5-byte envelope framing.
    $streamingRequest = $builder->build(
        interopStep(RpcProtocol::Connect, [new Parameter('a', null, 5), new Parameter('b', null, 3)]),
        interopContext(),
        interopDocument(),
        interopResolvedOperation(RpcProtocol::Connect, responseStreaming: true),
    );

    expect($streamingRequest->getHeaderLine('Content-Type'))->toBe('application/connect+proto')
        ->and((string) $streamingRequest->getBody())->toBe($codec->frame($codec->encodeBinary(interopRequestFields(), ['a' => 5, 'b' => 3])));

    // Connect HTTP 404 JSON error response maps to rpc code `not_found` and message `missing`.
    $transfer = $mapper->map(
        new Response(404, ['Content-Type' => 'application/json'], '{"code":"not_found","message":"missing"}'),
        RpcProtocol::Connect,
        interopResponseFields(),
    );

    expect($transfer->status())->toBe('not_found')
        ->and($transfer->hasFailure())->toBeTrue()
        ->and($transfer->failureCategory())->toBe('rpc-error')
        ->and($transfer->meta())->toBe(['rpc.error' => 'not_found', 'rpc.message' => 'missing'])
        ->and($transfer->hasView('json'))->toBeFalse()
        ->and($transfer->hasView('proto'))->toBeFalse();

    // Connect error without optional `message` field still maps cleanly.
    $noMsgTransfer = $mapper->map(
        new Response(503, ['Content-Type' => 'application/json; charset=utf-8'], '{"code":"unavailable"}'),
        RpcProtocol::Connect,
        interopResponseFields(),
    );

    expect($noMsgTransfer->status())->toBe('unavailable')
        ->and($noMsgTransfer->failureCategory())->toBe('rpc-error')
        ->and($noMsgTransfer->meta())->toBe(['rpc.error' => 'unavailable', 'rpc.message' => null]);

    // End-to-end executor flow confirms Connect unary sends application/proto and surfaces rpc-error outcome.
    $captured = null;
    $executor = interopExecutor(
        interopResolvedOperation(RpcProtocol::Connect),
        new Response(404, ['Content-Type' => 'application/json'], '{"code":"not_found","message":"missing"}'),
        $captured,
    );

    $outcome = $executor->execute(
        interopStep(RpcProtocol::Connect, [new Parameter('a', null, 5), new Parameter('b', null, 3)]),
        interopContext(),
        interopDocument(),
        'exec-connect',
    );

    expect($captured)->not->toBeNull()
        ->and($captured->getHeaderLine('Content-Type'))->toBe('application/proto')
        ->and($outcome->isFailed())->toBeTrue()
        ->and($outcome->failureCategory)->toBe('rpc-error')
        ->and($outcome->responseBody['rpc.error'])->toBe('not_found')
        ->and($outcome->responseBody['rpc.message'])->toBe('missing');
});

test('it_parses_twirp_json_error_bodies', function (): void {
    $mapper = new RpcResponseTransferMapper(new RpcMessageCodec());

    // Twirp HTTP 400 JSON error body maps to rpc-error with Twirp code and msg (not generic transport).
    $transfer = $mapper->map(
        new Response(400, ['Content-Type' => 'application/json'], '{"code":"invalid_argument","msg":"bad id"}'),
        RpcProtocol::Twirp,
        interopResponseFields(),
    );

    expect($transfer->status())->toBe('invalid_argument')
        ->and($transfer->hasFailure())->toBeTrue()
        ->and($transfer->failureCategory())->toBe('rpc-error')
        ->and($transfer->meta())->toBe(['rpc.error' => 'invalid_argument', 'rpc.message' => 'bad id'])
        ->and($transfer->hasView('json'))->toBeFalse()
        ->and($transfer->hasView('proto'))->toBeFalse();

    // Charset parameter on Content-Type and HTTP 5xx Twirp JSON errors are handled identically.
    $serverErr = $mapper->map(
        new Response(500, ['Content-Type' => 'application/json; charset=utf-8'], '{"code":"internal","msg":"db offline","meta":{"retryable":"true"}}'),
        RpcProtocol::Twirp,
        interopResponseFields(),
    );

    expect($serverErr->status())->toBe('internal')
        ->and($serverErr->failureCategory())->toBe('rpc-error')
        ->and($serverErr->meta())->toBe(['rpc.error' => 'internal', 'rpc.message' => 'db offline']);

    // HTTP 200 JSON payload containing a `code` field is a valid response, never an RPC error.
    $okJson = $mapper->map(
        new Response(200, ['Content-Type' => 'application/json'], '{"code":"OK-1","msg":"created"}'),
        RpcProtocol::Twirp,
        interopResponseFields(),
    );

    expect($okJson->hasFailure())->toBeFalse()
        ->and($okJson->status())->toBe(200)
        ->and($okJson->view('json'))->toBe(['code' => 'OK-1', 'msg' => 'created']);

    // Non-JSON / malformed / missing-code 4xx-5xx responses still fall back to transport errors.
    foreach ([
        new Response(502, ['Content-Type' => 'text/plain'], 'Bad Gateway'),
        new Response(500, ['Content-Type' => 'application/json'], '{not-json'),
        new Response(400, ['Content-Type' => 'application/json'], '{"msg":"no code"}'),
        new Response(400, ['Content-Type' => 'application/json'], '{"code":"","msg":"empty"}'),
        new Response(400, ['Content-Type' => 'application/json'], '{"code":400,"msg":"int code"}'),
    ] as $transportResponse) {
        $fallback = $mapper->map($transportResponse, RpcProtocol::Twirp, interopResponseFields());
        expect($fallback->hasFailure())->toBeTrue()
            ->and($fallback->failureCategory())->toBe('transport')
            ->and($fallback->status())->toBe($transportResponse->getStatusCode());
    }

    // End-to-end executor confirms Twirp JSON error maps to rpc-error category (not transport).
    $executor = interopExecutor(
        interopResolvedOperation(RpcProtocol::Twirp),
        new Response(400, ['Content-Type' => 'application/json'], '{"code":"invalid_argument","msg":"bad id"}'),
    );
    $outcome = $executor->execute(
        interopStep(RpcProtocol::Twirp),
        interopContext(),
        interopDocument(),
        'exec-twirp',
    );

    expect($outcome->isFailed())->toBeTrue()
        ->and($outcome->failureCategory)->toBe('rpc-error')
        ->and($outcome->responseBody['rpc.error'])->toBe('invalid_argument')
        ->and($outcome->responseBody['rpc.message'])->toBe('bad id');
});

test('it_parses_grpc_web_trailers_and_rejects_non_numeric_grpc_status', function (): void {
    $codec = new RpcMessageCodec();
    $mapper = new RpcResponseTransferMapper($codec);
    $protoBytes = $codec->encodeBinary(interopResponseFields(), ['result' => 42]);
    $dataFrame = $codec->frame($protoBytes);

    // S3 part 1: gRPC-Web HTTP 200 with 0x00 data frame + 0x80 trailer frame (grpc-status: 7).
    $dataPlusErrorTrailer = $dataFrame.interopTrailerFrame("grpc-status: 7\r\ngrpc-message: denied\r\n");
    $denied = $mapper->map(
        new Response(200, ['Content-Type' => 'application/grpc-web+proto'], $dataPlusErrorTrailer),
        RpcProtocol::GrpcWeb,
        interopResponseFields(),
    );

    expect($denied->status())->toBe(7)
        ->and($denied->hasFailure())->toBeTrue()
        ->and($denied->failureCategory())->toBe('rpc-error')
        ->and($denied->meta())->toBe(['rpc.error' => 7, 'rpc.message' => 'denied'])
        ->and($denied->hasView('proto'))->toBeFalse();

    // gRPC-Web HTTP 200 trailers-only error (no 0x00 data frame, only 0x80 trailer frame).
    $trailersOnlyError = interopTrailerFrame("grpc-status: 7\r\ngrpc-message: access%20denied\r\n");
    $trailersOnly = $mapper->map(
        new Response(200, ['Content-Type' => 'application/grpc-web+proto'], $trailersOnlyError),
        RpcProtocol::GrpcWeb,
        interopResponseFields(),
    );

    expect($trailersOnly->status())->toBe(7)
        ->and($trailersOnly->hasFailure())->toBeTrue()
        ->and($trailersOnly->failureCategory())->toBe('rpc-error')
        ->and($trailersOnly->meta())->toBe(['rpc.error' => 7, 'rpc.message' => 'access denied']);

    // gRPC-Web HTTP 200 with 0x00 data frame + 0x80 OK trailer succeeds with status 0 and decoded proto view.
    $dataPlusOkTrailer = $dataFrame.interopTrailerFrame("grpc-status: 0\r\n");
    $ok = $mapper->map(
        new Response(200, ['Content-Type' => 'application/grpc-web+proto'], $dataPlusOkTrailer),
        RpcProtocol::GrpcWeb,
        interopResponseFields(),
    );

    expect($ok->status())->toBe(0)
        ->and($ok->hasFailure())->toBeFalse()
        ->and($ok->view('proto'))->toBe(['result' => 42]);

    // gRPC-Web HTTP 200 trailers-only OK succeeds with status 0 and no false unframing error.
    $trailersOnlyOk = $mapper->map(
        new Response(200, ['Content-Type' => 'application/grpc-web+proto'], interopTrailerFrame("grpc-status: 0\r\n")),
        RpcProtocol::GrpcWeb,
        interopResponseFields(),
    );

    expect($trailersOnlyOk->status())->toBe(0)
        ->and($trailersOnlyOk->hasFailure())->toBeFalse()
        ->and($trailersOnlyOk->hasView('proto'))->toBeFalse();

    // gRPC-Web HTTP 200 with header grpc-status: 0 overridden by non-zero 0x80 trailer must fail.
    $overridden = $mapper->map(
        new Response(200, ['Content-Type' => 'application/grpc-web+proto', 'Grpc-Status' => '0'], $dataPlusErrorTrailer),
        RpcProtocol::GrpcWeb,
        interopResponseFields(),
    );

    expect($overridden->status())->toBe(7)
        ->and($overridden->hasFailure())->toBeTrue()
        ->and($overridden->failureCategory())->toBe('rpc-error');

    // S3 part 2 & C1: non-numeric grpc-status headers MUST NEVER succeed as status 0 (OK).
    $invalidStatuses = ['invalid', '', '   ', '0abc', '-1', '1.5', '+0', '99999999999999999999999999'];
    foreach ([RpcProtocol::Grpc, RpcProtocol::GrpcWeb] as $protocol) {
        foreach ($invalidStatuses as $badStatus) {
            $rejected = $mapper->map(
                new Response(200, ['Grpc-Status' => $badStatus, 'Content-Type' => 'application/grpc'], $dataFrame),
                $protocol,
                interopResponseFields(),
            );

            expect($rejected->status())->not->toBe(0)
                ->and($rejected->hasFailure())->toBeTrue()
                ->and($rejected->failureCategory())->toBe('transport')
                ->and($rejected->hasView('proto'))->toBeFalse()
                ->and((string) ($rejected->meta()['error'] ?? ''))->toContain('grpc-status');
        }
    }

    // Non-numeric grpc-status inside a gRPC-Web 0x80 trailer frame is also rejected.
    $badTrailer = $mapper->map(
        new Response(200, ['Content-Type' => 'application/grpc-web+proto'], $dataFrame.interopTrailerFrame("grpc-status: invalid\r\n")),
        RpcProtocol::GrpcWeb,
        interopResponseFields(),
    );

    expect($badTrailer->status())->not->toBe(0)
        ->and($badTrailer->hasFailure())->toBeTrue()
        ->and($badTrailer->hasView('proto'))->toBeFalse();

    // An invalid HTTP grpc-status header cannot be masked by a 0x80 trailer saying grpc-status: 0.
    $maskedAttempt = $mapper->map(
        new Response(200, ['Content-Type' => 'application/grpc-web+proto', 'Grpc-Status' => 'invalid'], $dataPlusOkTrailer),
        RpcProtocol::GrpcWeb,
        interopResponseFields(),
    );

    expect($maskedAttempt->status())->not->toBe(0)
        ->and($maskedAttempt->hasFailure())->toBeTrue()
        ->and($maskedAttempt->hasView('proto'))->toBeFalse();

    // Compressed trailer frame (0x81) or truncated trailing bytes must fail unframing and never succeed.
    foreach ([
        $dataFrame."\x81\x00\x00\x00\x00",
        $dataFrame."\x80\x00\x00",
        $dataFrame."\x80\x00\x00\x00\x20short",
    ] as $malformedBody) {
        $badFrame = $mapper->map(
            new Response(200, ['Content-Type' => 'application/grpc-web+proto'], $malformedBody),
            RpcProtocol::GrpcWeb,
            interopResponseFields(),
        );

        expect($badFrame->hasFailure())->toBeTrue()
            ->and($badFrame->failureCategory())->toBe('transport')
            ->and($badFrame->hasView('proto'))->toBeFalse();
    }
});
