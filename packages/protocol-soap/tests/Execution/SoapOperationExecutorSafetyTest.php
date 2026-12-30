<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Soap\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\Soap\Exceptions\InvalidSoapPolicyException;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapExecutionException;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapPolicyViolationException;
use Alama\Arazzo\Protocol\Soap\Execution\SoapFaultMapper;
use Alama\Arazzo\Protocol\Soap\Execution\SoapHostResolver;
use Alama\Arazzo\Protocol\Soap\Execution\SoapOperationExecutor;
use Alama\Arazzo\Protocol\Soap\Execution\SoapOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Soap\Execution\SoapRequestBuilder;
use Alama\Arazzo\Protocol\Soap\Execution\WsdlOperationResolver;
use Alama\Arazzo\Protocol\Soap\Policy\SoapNetworkPolicy;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Protocol\Soap\Policy\SoapTransferPolicy;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransferMapper;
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

function soapSafetyResolver(array $map): SoapHostResolver
{
    return new class($map) extends SoapHostResolver
    {
        /** @param array<string, list<string>> $map */
        public function __construct(private readonly array $map) {}

        public function resolveIps(string $host): array
        {
            return $this->map[strtolower($host)] ?? [];
        }
    };
}

function soapSafetyDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [new SourceDescription('calculator', 'calculator.wsdl', SourceType::Wsdl)],
        [],
        new Components([], [], [], []),
        [],
    );
}

function soapSafetyStep(?int $timeoutMs = null): Step
{
    return new Step(
        'add',
        null,
        new StepTarget(operationName: '$sourceDescriptions.calculator.Add'),
        new StepFlow(timeout: $timeoutMs),
        new StepIo(),
    );
}

function soapSafetyContext(): WorkflowContext
{
    return new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');
}

function buildSoapSafetyExecutor(
    ClientInterface $client,
    string $serverUrl = 'https://soap.example.com/service',
    ?SoapHostResolver $resolver = null,
    ?SoapPolicy $policy = null,
): SoapOperationExecutor {
    $resolved = new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.wsdl', SourceType::Wsdl),
        normalized: new NormalizedOpenApiOperation(
            path: 'Add',
            method: 'POST',
            resolvedServerUrl: $serverUrl,
            headerParameters: [
                'Content-Type' => ['value' => 'text/xml; charset=utf-8'],
                'SOAPAction' => ['value' => 'urn:calculator:Add'],
            ],
            requestBodies: ['application/xml' => [
                'xsdElement' => 'tns:Add',
                'schema' => null,
                'portType' => 'CalculatorSoap',
                'soapVersion' => '1.1',
                'namespace' => 'urn:calculator',
            ]],
            responses: ['application/xml' => ['xsdElement' => 'tns:AddResponse', 'schema' => null]],
        ),
        operationName: 'Add',
    );

    $fakeResolver = new class($resolved) extends WsdlOperationResolver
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
        public function evaluate(Expression $expression, EvaluationContext $context): mixed
        {
            return $expression->raw;
        }
    };

    $psr17 = new HttpFactory();
    $executor = new SoapOperationExecutor(
        operationResolver: $fakeResolver,
        requestBuilder: new SoapRequestBuilder($psr17, $psr17, $mockExpression),
        httpClient: $client,
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    );

    if ($resolver !== null) {
        $executor = $executor->withHostResolver($resolver);
    }

    if ($policy !== null) {
        $executor = $executor->withPolicy($policy);
    }

    return $executor;
}

test('it_blocks_redirects_and_oversized_responses', function (): void {
    // 1. Guzzle dispatch passes CURLOPT_RESOLVE, allow_redirects=false, connect_timeout, and timeout.
    $capturedOptions = [];
    $validXml = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';

    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->once()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return $method === 'POST' && $uri === 'https://soap.example.com/service';
    })->andReturn(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $validXml));

    $resolver = soapSafetyResolver(['soap.example.com' => ['93.184.216.34']]);
    $policy = SoapPolicy::default()
        ->withConnectTimeout(4.0)
        ->withTimeoutSeconds(12.0);
    $executor = buildSoapSafetyExecutor($guzzle, 'https://soap.example.com/service', $resolver, $policy);

    $outcome = $executor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-pin');
    expect($outcome->isFailed())->toBeFalse()
        ->and($outcome->statusCode)->toBe(200)
        ->and($capturedOptions[0]['allow_redirects'])->toBeFalse()
        ->and($capturedOptions[0]['http_errors'])->toBeFalse()
        ->and($capturedOptions[0]['connect_timeout'])->toBe(4.0)
        ->and($capturedOptions[0]['timeout'])->toBe(12.0)
        ->and($capturedOptions[0]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['soap.example.com:443:93.184.216.34']);

    // 2. 302 redirect to metadata IP is rejected with typed SoapPolicyViolationException before reading body.
    $redirectBody = Mockery::mock(StreamInterface::class);
    $redirectBody->shouldNotReceive('read');
    $redirectBody->shouldReceive('close')->once();
    $redirectClient = Mockery::mock(Client::class);
    $redirectClient->shouldReceive('request')->once()->andReturn(
        new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/'], $redirectBody),
    );

    $redirectExecutor = buildSoapSafetyExecutor($redirectClient, 'https://soap.example.com/service', $resolver);
    try {
        $redirectExecutor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-redir');
        test()->fail('Expected SoapPolicyViolationException on 302 redirect');
    } catch (SoapPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(SoapPolicyViolationException::CODE_REDIRECT_REFUSED)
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
        $chunk = str_repeat('z', min($length, 40));
        $bytesRead += strlen($chunk);

        return $chunk;
    });
    $oversizedStream->shouldReceive('close')->once();

    $streamClient = Mockery::mock(Client::class);
    $streamClient->shouldReceive('request')->once()->andReturn(new Response(200, [], $oversizedStream));

    $cappedPolicy = SoapPolicy::default()->withMaxResponseBytes(64);
    $streamExecutor = buildSoapSafetyExecutor($streamClient, 'https://soap.example.com/service', $resolver, $cappedPolicy);

    try {
        $streamExecutor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-oom');
        test()->fail('Expected SoapPolicyViolationException on oversized streaming response');
    } catch (SoapPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(SoapPolicyViolationException::CODE_RESPONSE_TOO_LARGE)
            ->and($bytesRead)->toBeLessThanOrEqual(65)
            ->and($reads)->toBe(2);
    }

    // 4. Oversized Content-Length header is rejected before reading stream.
    $clStream = Mockery::mock(StreamInterface::class);
    $clStream->shouldNotReceive('read');
    $clStream->shouldReceive('close')->once();
    $clClient = Mockery::mock(Client::class);
    $clClient->shouldReceive('request')->once()->andReturn(new Response(200, ['Content-Length' => '512'], $clStream));

    $clExecutor = buildSoapSafetyExecutor($clClient, 'https://soap.example.com/service', $resolver, $cappedPolicy);
    expect(fn () => $clExecutor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-cl'))
        ->toThrow(SoapPolicyViolationException::class, '64-byte');
});

it('forwards step and SourcePolicy timeout overrides to Guzzle dispatch', function (): void {
    $capturedOptions = [];
    $validXml = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';

    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->twice()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return true;
    })->andReturn(
        new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $validXml),
        new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $validXml),
    );

    $resolver = soapSafetyResolver(['soap.example.com' => ['93.184.216.34']]);
    $executor = buildSoapSafetyExecutor($guzzle, 'https://soap.example.com/service', $resolver);

    $sourceCtx = soapSafetyContext()->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(7.5));
    $executor->execute(soapSafetyStep(), $sourceCtx, soapSafetyDocument(), 'exec-src-to');
    $executor->execute(soapSafetyStep(2500), $sourceCtx, soapSafetyDocument(), 'exec-step-to');

    expect($capturedOptions[0]['timeout'])->toBe(7.5)
        ->and($capturedOptions[1]['timeout'])->toBe(2.5);
});

it('refuses non-Guzzle PSR-18 clients and non-cURL Guzzle handlers by default unless allowUnsafeClient is opted in', function (): void {
    $resolver = soapSafetyResolver(['soap.example.com' => ['93.184.216.34']]);
    $validXml = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';

    // 1. Non-Guzzle PSR-18 client fails closed by default.
    $psrClient = new class(new Response(200, ['Content-Type' => 'text/xml'], $validXml)) implements ClientInterface
    {
        public ?RequestInterface $lastRequest = null;

        public function __construct(private readonly ResponseInterface $response) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->lastRequest = $request;

            return $this->response;
        }
    };
    $defaultExecutor = buildSoapSafetyExecutor($psrClient, 'https://soap.example.com/service', $resolver);

    try {
        $defaultExecutor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-non-guzzle');
        test()->fail('Expected SoapPolicyViolationException for non-Guzzle PSR-18 client');
    } catch (SoapPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(SoapPolicyViolationException::CODE_NON_GUZZLE_CLIENT)
            ->and($psrClient->lastRequest)->toBeNull();
    }

    // 2. Non-cURL Guzzle handler (StreamHandler / MockHandler) fails closed when pinning is required.
    foreach ([
        new Client(['handler' => new StreamHandler()]),
        new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'text/xml'], $validXml)]))]),
    ] as $unpinnedClient) {
        $unpinnedExecutor = buildSoapSafetyExecutor($unpinnedClient, 'https://soap.example.com/service', $resolver);

        try {
            $unpinnedExecutor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-unpinned');
            test()->fail('Expected SoapPolicyViolationException for unpinned Guzzle handler');
        } catch (SoapPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(SoapPolicyViolationException::CODE_UNPINNED_DISPATCH);
        }
    }

    // 3. Explicit opt-in permits non-Guzzle PSR-18 while still enforcing redirects & byte cap.
    $optedIn = SoapPolicy::default()->withAllowUnsafeClient(true);
    $okOutcome = buildSoapSafetyExecutor($psrClient, 'https://soap.example.com/service', $resolver, $optedIn)
        ->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-optin');
    expect($okOutcome->isFailed())->toBeFalse()
        ->and($okOutcome->statusCode)->toBe(200);
});

it('returns typed failed StepExecutionOutcome with null statusCode on SOAP transport failure', function (): void {
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            throw new class('connection refused') extends RuntimeException implements ClientExceptionInterface {};
        }
    };
    $policy = SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true);
    $executor = buildSoapSafetyExecutor($client, 'http://localhost:8080/soap/calculator', null, $policy);

    $outcome = $executor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-err');

    expect($outcome->isFailed())->toBeTrue()
        ->and($outcome->statusCode)->toBeNull()
        ->and($outcome->failureCategory)->toBe('transport')
        ->and($outcome->exception)->toBeInstanceOf(ClientExceptionInterface::class)
        ->and($outcome->responseBody['error'] ?? null)->toBe('connection refused')
        ->and($outcome->targetUrl())->toBe('http://localhost:8080/soap/calculator')
        ->and($outcome->requestMethod())->toBe('POST');
});

it('enforces SoapPolicy blockUnresolvable and validates transfer policy bounds', function (): void {
    $guard = new SoapOutboundSafetyGuard(soapSafetyResolver([]));

    // Default SoapPolicy fails open for unresolvable hostnames.
    expect($guard->assertTargetAllowed(new Uri('https://missing.invalid/soap'), SoapPolicy::default()))
        ->toBe([]);

    // Opt-in blockUnresolvable rejects unresolvable hostnames fail-closed.
    $strictPolicy = SoapPolicy::default()->withBlockUnresolvable(true);
    expect($strictPolicy->blockUnresolvable)->toBeTrue();
    expect(fn () => $guard->assertTargetAllowed(new Uri('https://missing.invalid/soap'), $strictPolicy))
        ->toThrow(SoapPolicyViolationException::class, 'could not be resolved');

    // Transfer & network policy validation + withers.
    expect(fn () => new SoapNetworkPolicy(allowedSchemes: ['   ']))
        ->toThrow(InvalidSoapPolicyException::class);
    expect(fn () => SoapPolicy::default()->withMaxResponseBytes(0))
        ->toThrow(InvalidSoapPolicyException::class);
    expect(fn () => SoapPolicy::default()->withConnectTimeout(0.0))
        ->toThrow(InvalidSoapPolicyException::class);
    expect(fn () => SoapPolicy::default()->withTimeoutSeconds(-1.0))
        ->toThrow(InvalidSoapPolicyException::class);
    expect(fn () => new SoapTransferPolicy(connectTimeout: 15.0, timeoutSeconds: 5.0))
        ->toThrow(InvalidSoapPolicyException::class);

    $composed = SoapPolicy::default()
        ->withNetwork(SoapNetworkPolicy::default()->withBlockUnresolvable(true))
        ->withTransfer(SoapTransferPolicy::default()->withMaxResponseBytes(2048));
    expect($composed->blockUnresolvable)->toBeTrue()
        ->and($composed->maxResponseBytes)->toBe(2048)
        ->and($composed->transfer->exceedsResponseCap(2049))->toBeTrue()
        ->and($composed->transfer->exceedsResponseCap(2048))->toBeFalse();

    // Missing SOAP request body metadata throws SoapExecutionException and records span failure cleanly.
    $badResolved = new ResolvedOperation(
        source: new SourceDescription('calculator', 'calculator.wsdl', SourceType::Wsdl),
        normalized: new NormalizedOpenApiOperation(path: 'Add', method: 'POST', resolvedServerUrl: 'https://soap.example.com/service'),
        operationName: 'Add',
    );
    $badResolver = new class($badResolved) extends WsdlOperationResolver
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
    $badExecutor = new SoapOperationExecutor(
        operationResolver: $badResolver,
        requestBuilder: new SoapRequestBuilder($psr17, $psr17, new class() extends TestExpression {}),
        httpClient: Mockery::mock(Client::class),
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    );
    expect(fn () => $badExecutor->execute(soapSafetyStep(), soapSafetyContext(), soapSafetyDocument(), 'exec-bad'))
        ->toThrow(SoapExecutionException::class);
});
