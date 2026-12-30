<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\Rpc\Exceptions\InvalidRpcPolicyException;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcExecutionException;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcPolicyViolationException;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcFailureMapper;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcHostResolver;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcIpNetworkMatcher;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcRequestBuilder;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcNetworkPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcTransferPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\ProtobufOperationResolver;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransferMapper;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Mockery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

function rpcSafetyResolver(array $map): RpcHostResolver
{
    return new class($map) extends RpcHostResolver
    {
        /** @param array<string, list<string>> $map */
        public function __construct(private readonly array $map) {}

        public function resolveIps(string $host): array
        {
            return $this->map[strtolower($host)] ?? [];
        }
    };
}

function rpcSafetyBody(int $result): string
{
    $codec = new RpcMessageCodec();
    $message = $codec->encodeBinary(
        [['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false]],
        ['result' => $result],
    );

    return $codec->frame($message);
}

function rpcSafetyDocument(): ArazzoDocument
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

function rpcSafetyStep(?int $timeoutMs = null): Step
{
    return new Step(
        'add',
        null,
        StepTarget::rpc('$sourceDescriptions.calculator.CalculatorService/Add', RpcProtocol::Grpc),
        new StepFlow(timeout: $timeoutMs),
        new StepIo(),
    );
}

function rpcSafetyContext(): WorkflowContext
{
    return new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');
}

function buildRpcSafetyExecutor(
    ClientInterface $client,
    string $url = 'https://rpc.example.com',
    ?RpcHostResolver $resolver = null,
    ?RpcOutboundSafetyPolicy $policy = null,
): RpcOperationExecutor {
    $resolved = new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf),
        normalized: new NormalizedOpenApiOperation(
            path: 'CalculatorService/Add',
            method: 'POST',
            resolvedServerUrl: $url,
            requestBodies: ['application/protobuf' => [
                'requestFields' => [
                    ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
                    ['name' => 'b', 'type' => 'int32', 'number' => 2, 'repeated' => false],
                ],
                'responseFields' => [
                    ['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false],
                ],
            ]],
        ),
        rpcProtocol: RpcProtocol::Grpc,
    );

    $fakeResolver = new class($resolved) extends ProtobufOperationResolver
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

    $mockExpression = new class() extends TestExpression
    {
        public function evaluate(SpecExpression $expression, EvaluationContext $context): mixed
        {
            return $expression->raw;
        }
    };

    $psr17 = new HttpFactory();
    $executor = new RpcOperationExecutor(
        operationResolver: $fakeResolver,
        requestBuilder: new RpcRequestBuilder($psr17, $psr17, $mockExpression, new RpcMessageCodec()),
        httpClient: $client,
        responseMapper: new RpcResponseTransferMapper(new RpcMessageCodec()),
        failureMapper: new RpcFailureMapper(),
    );

    $effectivePolicy = $policy ?? RpcOutboundSafetyPolicy::default();
    if ($resolver !== null) {
        return $executor->withSafetyGuard(new RpcOutboundSafetyGuard($effectivePolicy, $resolver));
    }

    return $executor->withSafetyPolicy($effectivePolicy);
}

test('it_returns_typed_transport_failure_without_synthetic_500', function (): void {
    // 1. PSR-18 ClientExceptionInterface produces typed failed outcome with statusCode: null (never 500).
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            throw new class('connection refused') extends RuntimeException implements ClientExceptionInterface {};
        }
    };
    $policy = RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true);
    $executor = buildRpcSafetyExecutor($client, 'https://198.51.100.10:9090', null, $policy);

    $outcome = $executor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-err');

    expect($outcome->isFailed())->toBeTrue()
        ->and($outcome->statusCode)->toBeNull()
        ->and($outcome->failureCategory)->toBe('transport')
        ->and($outcome->exception)->toBeInstanceOf(ClientExceptionInterface::class)
        ->and($outcome->responseBody['error'] ?? null)->toBe('connection refused')
        ->and($outcome->targetUrl())->toBe('https://198.51.100.10:9090/CalculatorService/Add')
        ->and($outcome->requestMethod())->toBe('POST');

    // 2. RpcOutboundSafetyPolicy enforces allowedHosts, deniedHosts, wildcards, CIDRs, and blockUnresolvable.
    $resolver = rpcSafetyResolver([
        'rpc.example.com' => ['93.184.216.34'],
        'evil.example.com' => ['93.184.216.34'],
        'missing.invalid' => [],
    ]);

    $allowList = RpcOutboundSafetyPolicy::default()->withAllowedHosts(['*.example.com', '198.51.100.0/24']);
    $allowGuard = new RpcOutboundSafetyGuard($allowList, $resolver);
    expect($allowGuard->assertTargetAllowed(new Uri('https://rpc.example.com/Svc/Call')))->toBe(['93.184.216.34'])
        ->and($allowGuard->assertTargetAllowed(new Uri('https://198.51.100.42/Svc/Call')))->toBe([]);
    expect(fn () => $allowGuard->assertTargetAllowed(new Uri('https://example.com/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class);
    expect(fn () => $allowGuard->assertTargetAllowed(new Uri('https://other.org/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class);

    $denyList = RpcOutboundSafetyPolicy::default()->withDeniedHosts(['evil.example.com', '93.184.216.0/24']);
    $denyGuard = new RpcOutboundSafetyGuard($denyList, $resolver);
    expect(fn () => $denyGuard->assertTargetAllowed(new Uri('https://evil.example.com/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class);
    expect(fn () => $denyGuard->assertTargetAllowed(new Uri('https://rpc.example.com/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class, '93.184.216.34');

    $strictGuard = new RpcOutboundSafetyGuard(
        RpcOutboundSafetyPolicy::default()->withBlockUnresolvable(true),
        $resolver,
    );
    expect(fn () => $strictGuard->assertTargetAllowed(new Uri('https://missing.invalid/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class, 'could not be resolved');

    // 3. Invalid network & transfer bounds throw InvalidRpcPolicyException.
    expect(fn () => new RpcNetworkPolicy(allowedSchemes: []))
        ->toThrow(InvalidRpcPolicyException::class);
    expect(fn () => RpcOutboundSafetyPolicy::default()->withMaxResponseBytes(0))
        ->toThrow(InvalidRpcPolicyException::class);
    expect(fn () => RpcOutboundSafetyPolicy::default()->withConnectTimeout(0.0))
        ->toThrow(InvalidRpcPolicyException::class);
    expect(fn () => RpcOutboundSafetyPolicy::default()->withTimeoutSeconds(-1.0))
        ->toThrow(InvalidRpcPolicyException::class);
    expect(fn () => new RpcTransferPolicy(connectTimeout: 20.0, timeoutSeconds: 5.0))
        ->toThrow(InvalidRpcPolicyException::class);

    $composed = RpcOutboundSafetyPolicy::default()
        ->withNetwork(RpcNetworkPolicy::default()->withBlockUnresolvable(true))
        ->withTransfer(RpcTransferPolicy::default()->withMaxResponseBytes(2048));
    expect($composed->blockUnresolvable)->toBeTrue()
        ->and($composed->maxResponseBytes)->toBe(2048)
        ->and($composed->transfer->exceedsResponseCap(2049))->toBeTrue()
        ->and($composed->transfer->exceedsResponseCap(2048))->toBeFalse()
        ->and(RpcIpNetworkMatcher::matchesAnyPattern('93.184.216.34', ['', 'invalid/cidr']))->toBeFalse();

    // Missing RPC request body metadata throws RpcExecutionException and records span failure cleanly.
    $badResolved = new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.proto', SourceType::Protobuf),
        normalized: new NormalizedOpenApiOperation(path: 'CalculatorService/Add', method: 'POST', resolvedServerUrl: 'https://rpc.example.com'),
        rpcProtocol: RpcProtocol::Grpc,
    );
    $badResolver = new class($badResolved) extends ProtobufOperationResolver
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
    $psr17 = new HttpFactory();
    $badExecutor = new RpcOperationExecutor(
        operationResolver: $badResolver,
        requestBuilder: new RpcRequestBuilder($psr17, $psr17, new class() extends TestExpression {}, new RpcMessageCodec()),
        httpClient: Mockery::mock(Client::class),
        responseMapper: new RpcResponseTransferMapper(new RpcMessageCodec()),
        failureMapper: new RpcFailureMapper(),
    );
    expect(fn () => $badExecutor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-bad'))
        ->toThrow(RpcExecutionException::class);
});

test('it_pins_resolved_ips_and_blocks_redirects_and_oversized_responses_in_rpc', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->once()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return $method === 'POST' && $uri === 'https://rpc.example.com/CalculatorService/Add';
    })->andReturn(new Response(200, ['Grpc-Status' => '0', 'Content-Type' => 'application/grpc'], rpcSafetyBody(8)));

    $resolver = rpcSafetyResolver(['rpc.example.com' => ['93.184.216.34']]);
    $policy = RpcOutboundSafetyPolicy::default()
        ->withConnectTimeout(3.0)
        ->withTimeoutSeconds(9.0);
    $executor = buildRpcSafetyExecutor($guzzle, 'https://rpc.example.com', $resolver, $policy);

    $outcome = $executor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-rpc-pin');
    expect($outcome->isFailed())->toBeFalse()
        ->and($outcome->statusCode)->toBe(0)
        ->and($capturedOptions[0]['allow_redirects'])->toBeFalse()
        ->and($capturedOptions[0]['http_errors'])->toBeFalse()
        ->and($capturedOptions[0]['connect_timeout'])->toBe(3.0)
        ->and($capturedOptions[0]['timeout'])->toBe(9.0)
        ->and($capturedOptions[0]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['rpc.example.com:443:93.184.216.34']);

    // 2. 302 redirect to metadata IP is rejected before reading response body.
    $redirectBody = Mockery::mock(StreamInterface::class);
    $redirectBody->shouldNotReceive('read');
    $redirectBody->shouldReceive('close')->once();
    $redirectClient = Mockery::mock(Client::class);
    $redirectClient->shouldReceive('request')->once()->andReturn(
        new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/'], $redirectBody),
    );

    $redirectExecutor = buildRpcSafetyExecutor($redirectClient, 'https://rpc.example.com', $resolver);
    try {
        $redirectExecutor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-rpc-redir');
        test()->fail('Expected RpcPolicyViolationException on 302 redirect');
    } catch (RpcPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(RpcPolicyViolationException::CODE_REDIRECT_REFUSED)
            ->and($e->getMessage())->toContain('302')
            ->and($e->getMessage())->toContain('http://169.254.169.254/latest/meta-data/');
    }

    // 3. Oversized streaming response without Content-Length is rejected before buffering full payload.
    $bytesRead = 0;
    $reads = 0;
    $oversizedStream = Mockery::mock(StreamInterface::class);
    $oversizedStream->shouldReceive('isSeekable')->andReturn(false);
    $oversizedStream->shouldReceive('eof')->andReturnUsing(static fn (): bool => $reads >= 20);
    $oversizedStream->shouldReceive('read')->andReturnUsing(static function (int $length) use (&$reads, &$bytesRead): string {
        $reads++;
        $chunk = str_repeat('r', min($length, 40));
        $bytesRead += strlen($chunk);

        return $chunk;
    });
    $oversizedStream->shouldReceive('close')->once();

    $streamClient = Mockery::mock(Client::class);
    $streamClient->shouldReceive('request')->once()->andReturn(new Response(200, [], $oversizedStream));

    $cappedPolicy = RpcOutboundSafetyPolicy::default()->withMaxResponseBytes(64);
    $streamExecutor = buildRpcSafetyExecutor($streamClient, 'https://rpc.example.com', $resolver, $cappedPolicy);

    try {
        $streamExecutor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-rpc-oom');
        test()->fail('Expected RpcPolicyViolationException on oversized streaming response');
    } catch (RpcPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(RpcPolicyViolationException::CODE_RESPONSE_TOO_LARGE)
            ->and($bytesRead)->toBeLessThanOrEqual(65)
            ->and($reads)->toBe(2);
    }

    // 4. Oversized Content-Length header is rejected before reading stream.
    $clStream = Mockery::mock(StreamInterface::class);
    $clStream->shouldNotReceive('read');
    $clStream->shouldReceive('close')->once();
    $clClient = Mockery::mock(Client::class);
    $clClient->shouldReceive('request')->once()->andReturn(new Response(200, ['Content-Length' => '512'], $clStream));

    $clExecutor = buildRpcSafetyExecutor($clClient, 'https://rpc.example.com', $resolver, $cappedPolicy);
    expect(fn () => $clExecutor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-rpc-cl'))
        ->toThrow(RpcPolicyViolationException::class, '64-byte');
});

it('forwards step and SourcePolicy timeout overrides to Guzzle dispatch in RPC', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->twice()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return true;
    })->andReturn(
        new Response(200, ['Grpc-Status' => '0', 'Content-Type' => 'application/grpc'], rpcSafetyBody(8)),
        new Response(200, ['Grpc-Status' => '0', 'Content-Type' => 'application/grpc'], rpcSafetyBody(8)),
    );

    $resolver = rpcSafetyResolver(['rpc.example.com' => ['93.184.216.34']]);
    $executor = buildRpcSafetyExecutor($guzzle, 'https://rpc.example.com', $resolver);

    $sourceCtx = rpcSafetyContext()->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(6.0));
    $executor->execute(rpcSafetyStep(), $sourceCtx, rpcSafetyDocument(), 'exec-rpc-src-to');
    $executor->execute(rpcSafetyStep(1500), $sourceCtx, rpcSafetyDocument(), 'exec-rpc-step-to');

    expect($capturedOptions[0]['timeout'])->toBe(6.0)
        ->and($capturedOptions[1]['timeout'])->toBe(1.5);
});

it('refuses non-Guzzle PSR-18 clients and non-cURL Guzzle handlers by default in RPC unless allowUnsafeClient is opted in', function (): void {
    $resolver = rpcSafetyResolver(['rpc.example.com' => ['93.184.216.34']]);

    // 1. Non-Guzzle PSR-18 client fails closed by default.
    $psrClient = new class(new Response(200, ['Grpc-Status' => '0'], rpcSafetyBody(1))) implements ClientInterface
    {
        public ?RequestInterface $lastRequest = null;

        public function __construct(private readonly ResponseInterface $response) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->lastRequest = $request;

            return $this->response;
        }
    };
    $defaultExecutor = buildRpcSafetyExecutor($psrClient, 'https://rpc.example.com', $resolver);

    try {
        $defaultExecutor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-rpc-non-guzzle');
        test()->fail('Expected RpcPolicyViolationException for non-Guzzle PSR-18 client');
    } catch (RpcPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(RpcPolicyViolationException::CODE_NON_GUZZLE_CLIENT)
            ->and($psrClient->lastRequest)->toBeNull();
    }

    // 2. Non-cURL Guzzle handler (StreamHandler / MockHandler) fails closed when pinning is required.
    foreach ([
        new Client(['handler' => new StreamHandler()]),
        new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, ['Grpc-Status' => '0'], rpcSafetyBody(1))]))]),
    ] as $unpinnedClient) {
        $unpinnedExecutor = buildRpcSafetyExecutor($unpinnedClient, 'https://rpc.example.com', $resolver);

        try {
            $unpinnedExecutor->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-rpc-unpinned');
            test()->fail('Expected RpcPolicyViolationException for unpinned Guzzle handler');
        } catch (RpcPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(RpcPolicyViolationException::CODE_UNPINNED_DISPATCH);
        }
    }

    // 3. Explicit opt-in permits non-Guzzle PSR-18 dispatch.
    $optedIn = RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true);
    $okOutcome = buildRpcSafetyExecutor($psrClient, 'https://rpc.example.com', $resolver, $optedIn)
        ->execute(rpcSafetyStep(), rpcSafetyContext(), rpcSafetyDocument(), 'exec-rpc-optin');
    expect($okOutcome->isFailed())->toBeFalse()
        ->and($okOutcome->statusCode)->toBe(0);
});
