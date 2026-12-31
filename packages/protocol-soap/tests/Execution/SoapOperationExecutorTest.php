<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Soap\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Observability\NullSpan;
use Alama\Arazzo\Contracts\Observability\SpanInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression as ExpressionFacade;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapPolicyViolationException;
use Alama\Arazzo\Protocol\Soap\Execution\SoapFaultMapper;
use Alama\Arazzo\Protocol\Soap\Execution\SoapHostResolver;
use Alama\Arazzo\Protocol\Soap\Execution\SoapOperationExecutor;
use Alama\Arazzo\Protocol\Soap\Execution\SoapRequestBuilder;
use Alama\Arazzo\Protocol\Soap\Execution\WsdlOperationResolver;
use Alama\Arazzo\Protocol\Soap\Normalizer\WsdlSourceNormalizer;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Protocol\Soap\Resolver\XPathReplacementTargetResolver;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransfer;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransferMapper;
use Alama\Arazzo\Protocol\Soap\Validation\XsdResponseValidator;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\Fetchers\LocalFetcher;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;

class SoapExecutorMockEngine extends TestExpression
{
    public function evaluate(Expression $expression, EvaluationContext $context): mixed
    {
        return $expression->raw;
    }
}

class SoapExecutorFakeResolver extends WsdlOperationResolver
{
    public function __construct(private ResolvedOperation $resolved) {}

    public function supportsStep(Step $step, ArazzoDocument $document): bool
    {
        return true;
    }

    public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        return $this->resolved;
    }
}

class SoapExecutorFakeClient implements ClientInterface
{
    public ?RequestInterface $lastRequest = null;

    public bool $throwOnSend = false;

    public function __construct(private ResponseInterface $response) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if ($this->throwOnSend) {
            throw new SoapExecutorClientException('connection refused');
        }

        $this->lastRequest = $request;

        return $this->response;
    }
}

class SoapExecutorClientException extends RuntimeException implements ClientExceptionInterface {}

function soapExecutorDocument(): ArazzoDocument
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

function soapExecutorResolvedOperation(
    string $soapVersion = '1.1',
    string $serverUrl = 'http://localhost:8080/soap/calculator',
): ResolvedOperation {
    return new ResolvedOperation(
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
                'soapVersion' => $soapVersion,
                'namespace' => 'urn:calculator',
            ]],
            responses: ['application/xml' => ['xsdElement' => 'tns:AddResponse', 'schema' => null]],
        ),
        operationName: 'Add',
    );
}

function soapExecutor(SoapExecutorFakeClient $client, WsdlOperationResolver $resolver): SoapOperationExecutor
{
    $psr17 = new HttpFactory();

    return (new SoapOperationExecutor(
        operationResolver: $resolver,
        requestBuilder: new SoapRequestBuilder(
            requestFactory: $psr17,
            streamFactory: $psr17,
            expression: new SoapExecutorMockEngine(),
        ),
        httpClient: $client,
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    ))->withPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true));
}

function soapExecutorStep(array $parameters = [], string $operationName = '$sourceDescriptions.calculator.Add'): Step
{
    return new Step('add', null, new StepTarget(operationName: $operationName), new StepFlow(), new StepIo(parameters: $parameters));
}

function soapExecutorContext(): WorkflowContext
{
    return new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');
}

it('supports WSDL steps and rejects non-SOAP steps', function (): void {
    $executor = new SoapOperationExecutor(
        operationResolver: new WsdlOperationResolver(fetcher: new LocalFetcher(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true)), normalizer: new WsdlSourceNormalizer()),
        requestBuilder: new SoapRequestBuilder(
            requestFactory: new HttpFactory(),
            streamFactory: new HttpFactory(),
            expression: new SoapExecutorMockEngine(),
        ),
        httpClient: new SoapExecutorFakeClient(new Response(200)),
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    );

    $document = soapExecutorDocument();
    expect($executor->protocol())->toBe('soap')
        ->and($executor->isFallback())->toBeFalse();
    expect($executor->supports(soapExecutorStep(), $document))->toBeTrue();
    expect($executor->supports(new Step('a', null, new StepTarget(action: 'send'), new StepFlow(), new StepIo()), $document))->toBeFalse();
    expect($executor->supports(new Step('b', null, new StepTarget(operationName: '$sourceDescriptions.rest.Add'), new StepFlow(), new StepIo()), $document))->toBeFalse();
});

it('posts a SOAP 1.1 envelope and reports the mapped transfer on success', function (): void {
    $responseBody = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';
    $client = new SoapExecutorFakeClient(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $responseBody));
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation()));

    $outcome = $executor->execute(soapExecutorStep([new Parameter('a', null, 5), new Parameter('b', null, 3)]), soapExecutorContext(), soapExecutorDocument(), 'exec-1');

    expect($client->lastRequest)->not->toBeNull();
    expect((string) $client->lastRequest->getUri())->toBe('http://localhost:8080/soap/calculator');
    expect($client->lastRequest->getMethod())->toBe('POST');
    expect($client->lastRequest->getHeaderLine('Content-Type'))->toBe('text/xml; charset=utf-8');
    expect($client->lastRequest->getHeaderLine('SOAPAction'))->toBe('"urn:calculator:Add"');

    $body = (string) $client->lastRequest->getBody();
    expect($body)->toContain('soapenv:Envelope');
    expect($body)->toContain('<tns:Add xmlns:tns="urn:calculator">');
    expect($body)->toContain('<a>5</a>');
    expect($body)->toContain('<b>3</b>');

    expect($outcome->suspended)->toBeFalse();
    expect($outcome->statusCode)->toBe(200);
    expect($outcome->responseBody['transfer'])->toBeInstanceOf(SoapResponseTransfer::class);
    expect($outcome->failureCategory)->toBeNull();
});

it('overrides the soap action from a step parameter', function (): void {
    $responseBody = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';
    $client = new SoapExecutorFakeClient(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $responseBody));
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation()));

    $executor->execute(
        soapExecutorStep([new Parameter('message', null, 'hi'), new Parameter('soapAction', null, 'urn:custom-actions:Add')]),
        soapExecutorContext(),
        soapExecutorDocument(),
        'exec-1',
    );

    expect($client->lastRequest->getHeaderLine('SOAPAction'))->toBe('"urn:custom-actions:Add"');

    $body = (string) $client->lastRequest->getBody();
    expect($body)->toContain('<message>hi</message>');
    expect($body)->not->toContain('<soapAction>');
});

it('uses the SOAP 1.2 content type and drops the SOAPAction header on 1.2 operations', function (): void {
    $responseBody = '<soapenv:Envelope xmlns:soapenv="http://www.w3.org/2003/05/soap-envelope"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';
    $client = new SoapExecutorFakeClient(new Response(200, ['Content-Type' => 'application/soap+xml; charset=utf-8'], $responseBody));
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation('1.2')));

    $outcome = $executor->execute(soapExecutorStep([new Parameter('a', null, 5)]), soapExecutorContext(), soapExecutorDocument(), 'exec-1');

    expect($client->lastRequest->getHeaderLine('Content-Type'))->toBe('application/soap+xml; charset=utf-8; action="urn:calculator:Add"');
    expect($client->lastRequest->hasHeader('SOAPAction'))->toBeFalse();

    $body = (string) $client->lastRequest->getBody();
    expect($body)->toContain('xmlns:soapenv="http://www.w3.org/2003/05/soap-envelope"');

    expect($outcome->statusCode)->toBe(200);
    expect($outcome->responseBody['transfer'])->toBeInstanceOf(SoapResponseTransfer::class);
});

it('maps a SOAP fault returned with HTTP 200 into a failed outcome', function (): void {
    $faultBody = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><soapenv:Fault><faultcode>soapenv:Server</faultcode><faultstring>integer overflow</faultstring></soapenv:Fault></soapenv:Body></soapenv:Envelope>';
    $client = new SoapExecutorFakeClient(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $faultBody));
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation()));

    $outcome = $executor->execute(soapExecutorStep([new Parameter('a', null, 5), new Parameter('b', null, 3)]), soapExecutorContext(), soapExecutorDocument(), 'exec-1');

    expect($outcome->suspended)->toBeFalse();
    expect($outcome->failureCategory)->toBe('soap-fault');
    expect($outcome->responseBody['soap.faultcode'])->toBe('soapenv:Server');
    expect($outcome->responseBody['soap.faultstring'])->toBe('integer overflow');
    expect($outcome->responseBody['transfer'])->toBeInstanceOf(SoapResponseTransfer::class);
});

it('maps a SOAP 1.1 fault returned with HTTP 500 into a soap-fault outcome, not a transport failure', function (): void {
    $faultBody = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><soapenv:Fault><faultcode>soapenv:Client</faultcode><faultstring>Bad input</faultstring></soapenv:Fault></soapenv:Body></soapenv:Envelope>';
    $client = new SoapExecutorFakeClient(new Response(500, ['Content-Type' => 'text/xml; charset=utf-8'], $faultBody));
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation()));

    $outcome = $executor->execute(soapExecutorStep([new Parameter('a', null, 5), new Parameter('b', null, 3)]), soapExecutorContext(), soapExecutorDocument(), 'exec-1');

    expect($outcome->failureCategory)->toBe('soap-fault');
    expect($outcome->statusCode)->toBe(500);
    expect($outcome->responseBody['soap.faultcode'])->toBe('soapenv:Client');
    expect($outcome->responseBody['soap.faultstring'])->toBe('Bad input');
    expect($outcome->responseBody['transfer']->hasView('xml'))->toBeTrue();
});

it('maps a SOAP 1.2 Sender fault returned with HTTP 400 into a soap-fault outcome with subcode and detail', function (): void {
    $faultBody = '<env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope"><env:Body><env:Fault>'
        .'<env:Code><env:Value>env:Sender</env:Value><env:Subcode><env:Value xmlns:m="urn:calc">m:BadOperand</env:Value></env:Subcode></env:Code>'
        .'<env:Reason><env:Text xml:lang="en">Operand out of range</env:Text></env:Reason>'
        .'<env:Role>https://soap.example/calc</env:Role>'
        .'<env:Detail><m:Field xmlns:m="urn:calc">a</m:Field></env:Detail>'
        .'</env:Fault></env:Body></env:Envelope>';
    $client = new SoapExecutorFakeClient(new Response(400, ['Content-Type' => 'application/soap+xml; charset=utf-8'], $faultBody));
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation('1.2')));

    $outcome = $executor->execute(soapExecutorStep([new Parameter('a', null, -1)]), soapExecutorContext(), soapExecutorDocument(), 'exec-400');

    expect($outcome->failureCategory)->toBe('soap-fault');
    expect($outcome->statusCode)->toBe(400);
    expect($outcome->responseBody['soap.faultcode'])->toBe('env:Sender');
    expect($outcome->responseBody['soap.faultstring'])->toBe('Operand out of range');
    expect($outcome->responseBody['soap.faultsubcode'])->toBe('m:BadOperand');
    expect($outcome->responseBody['soap.faultactor'])->toBe('https://soap.example/calc');
    expect($outcome->responseBody['soap.faultdetail'])->toBe('<m:Field xmlns:m="urn:calc">a</m:Field>');
    expect($outcome->responseBody['transfer']->hasView('xml'))->toBeTrue();
});

it('maps a non-2xx response into a transport failure', function (): void {
    $client = new SoapExecutorFakeClient(new Response(502, ['Content-Type' => 'text/plain'], 'bad gateway'));
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation()));

    $outcome = $executor->execute(soapExecutorStep(), soapExecutorContext(), soapExecutorDocument(), 'exec-1');

    expect($outcome->failureCategory)->toBe('transport');
    expect($outcome->statusCode)->toBe(502);
    expect($outcome->responseBody['transfer'])->toBeInstanceOf(SoapResponseTransfer::class);
});

it('fails with the transport category when the client throws a transport exception', function (): void {
    $client = new SoapExecutorFakeClient(new Response(200));
    $client->throwOnSend = true;
    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation()));

    $outcome = $executor->execute(soapExecutorStep(), soapExecutorContext(), soapExecutorDocument(), 'exec-1');

    expect($outcome->isFailed())->toBeTrue()
        ->and($outcome->statusCode)->toBeNull()
        ->and($outcome->failureCategory)->toBe('transport')
        ->and($outcome->exception)->toBeInstanceOf(ClientExceptionInterface::class)
        ->and($outcome->responseBody['error'] ?? null)->toBe('connection refused');
});

it('applies SourcePolicy headers/timeout and emits Tier-2 logs and W3C traceparent spans', function (): void {
    $responseBody = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';
    $client = new SoapExecutorFakeClient(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $responseBody));

    $logs = [];
    $logger = new class($logs) extends AbstractLogger
    {
        /** @param list<string> $logs */
        public function __construct(public array &$logs) {}

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->logs[] = (string) $message;
        }
    };

    $spans = [];
    $tracer = new class($spans) implements TracerInterface
    {
        /** @param list<string> $spans */
        public function __construct(public array &$spans) {}

        public function startSpan(string $name, array $attributes = []): SpanInterface
        {
            $this->spans[] = $name;

            return new NullSpan();
        }

        public function injectContext(array &$carrier): void
        {
            $carrier['traceparent'] = '00-11111111111111111111111111111111-2222222222222222-01';
        }

        public function extractContext(array $carrier): ?array
        {
            return null;
        }
    };

    $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation()))
        ->withLogger($logger)
        ->withTracer($tracer);

    $context = soapExecutorContext()->withActiveSourcePolicy(
        SourcePolicy::default()
            ->withHeader('X-Soap-Tenant', 'acme')
            ->withHeader('SOAPAction', 'should-not-override')
            ->withTimeoutSeconds(7.5),
    );

    $outcome = $executor->execute(soapExecutorStep(), $context, soapExecutorDocument(), 'exec-1');

    expect($outcome->statusCode)->toBe(200)
        ->and($client->lastRequest->getHeaderLine('X-Soap-Tenant'))->toBe('acme')
        ->and($client->lastRequest->getHeaderLine('SOAPAction'))->toBe('"urn:calculator:Add"')
        ->and($client->lastRequest->getHeaderLine('traceparent'))->toBe('00-11111111111111111111111111111111-2222222222222222-01')
        ->and($spans)->toBe(['arazzo.soap.request'])
        ->and($logs)->toContain('Executed SOAP operation.');
});

it('wraps resolver RuntimeException as ExecutionException on execute and preflight', function (): void {
    $failingResolver = new class() extends WsdlOperationResolver
    {
        public function __construct() {}

        public function supportsStep(Step $step, ArazzoDocument $document): bool
        {
            return true;
        }

        public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
        {
            throw new RuntimeException('wsdl missing');
        }
    };

    $executor = soapExecutor(new SoapExecutorFakeClient(new Response(200)), $failingResolver);

    expect(fn () => $executor->preflight(soapExecutorStep(), soapExecutorDocument()))
        ->toThrow(ExecutionException::class, 'SOAP resolution failed');
    expect(fn () => $executor->execute(soapExecutorStep(), soapExecutorContext(), soapExecutorDocument(), 'exec-1'))
        ->toThrow(ExecutionException::class, 'SOAP resolution failed');
});

it('forwards $document when resolving XPath payload replacements in SoapRequestBuilder', function (): void {
    $psr17 = new HttpFactory();
    $builder = new SoapRequestBuilder(
        requestFactory: $psr17,
        streamFactory: $psr17,
        expression: ExpressionFacade::make(),
        replacementResolver: new XPathReplacementTargetResolver(),
    );

    $document = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info(title: 'Soap Doc', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [
            new SourceDescription(name: 'calculator', url: 'https://calc.example.com/calculator.wsdl', type: SourceType::Wsdl),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
        specVersion: SpecVersion::V1_1,
        self: 'https://example.com/flows/calc.arazzo.yaml',
    );

    $step = new Step(
        stepId: 'add',
        description: null,
        target: new StepTarget(operationName: '$sourceDescriptions.calculator.Add'),
        flow: new StepFlow(),
        io: new StepIo(
            parameters: [new Parameter(name: 'note', in: null, value: 'placeholder')],
            requestBody: new RequestBody(
                contentType: 'application/xml',
                payload: null,
                replacements: [
                    new PayloadReplacement(
                        target: "//*[local-name()='note']",
                        value: '{$self}|{$sourceDescriptions.calculator.url}',
                        targetSelectorType: 'xpath',
                    ),
                ],
            ),
        ),
    );

    $request = $builder->build($step, soapExecutorContext(), $document, soapExecutorResolvedOperation(), 'exec-1');

    expect((string) $request->getBody())
        ->toContain('https://example.com/flows/calc.arazzo.yaml|https://calc.example.com/calculator.wsdl');
});

test('it_blocks_ssrf_soap_endpoints', function (): void {
    $blockedEndpoints = [
        'link-local metadata IPv4' => ['http://169.254.169.254/soap', SoapPolicyViolationException::CODE_DENIED_HOST],
        'localhost default blocked' => ['http://localhost:8080/soap/calculator', SoapPolicyViolationException::CODE_DENIED_HOST],
        'subdomain localhost' => ['http://internal.localhost/soap', SoapPolicyViolationException::CODE_DENIED_HOST],
        'loopback IPv4' => ['http://127.0.0.1:8080/soap', SoapPolicyViolationException::CODE_DENIED_HOST],
        'private RFC1918 IPv4' => ['http://10.0.0.5/soap', SoapPolicyViolationException::CODE_DENIED_HOST],
        'non-canonical integer IPv4' => ['http://2852039166/soap', SoapPolicyViolationException::CODE_DENIED_HOST],
        'IPv4-mapped IPv6 metadata' => ['http://[::ffff:169.254.169.254]/soap', SoapPolicyViolationException::CODE_DENIED_HOST],
        'NAT64 embedded metadata' => ['http://[64:ff9b::169.254.169.254]/soap', SoapPolicyViolationException::CODE_DENIED_HOST],
        'file scheme' => ['file:///etc/passwd', SoapPolicyViolationException::CODE_SCHEME_REFUSED],
        'gopher scheme' => ['gopher://127.0.0.1:6379/_INFO', SoapPolicyViolationException::CODE_SCHEME_REFUSED],
    ];

    foreach ($blockedEndpoints as $label => [$endpoint, $expectedCode]) {
        $client = new SoapExecutorFakeClient(new Response(200));
        $psr17 = new HttpFactory();

        // Default SoapOperationExecutor without opt-in policy overrides must block SSRF targets.
        $executor = new SoapOperationExecutor(
            operationResolver: new SoapExecutorFakeResolver(soapExecutorResolvedOperation('1.1', $endpoint)),
            requestBuilder: new SoapRequestBuilder($psr17, $psr17, new SoapExecutorMockEngine()),
            httpClient: $client,
            responseMapper: new SoapResponseTransferMapper(),
            faultMapper: new SoapFaultMapper(),
        );

        try {
            $executor->execute(soapExecutorStep(), soapExecutorContext(), soapExecutorDocument(), 'exec-ssrf');
            test()->fail("Expected SoapPolicyViolationException for {$label} ({$endpoint})");
        } catch (SoapPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe($expectedCode)
                ->and($client->lastRequest)->toBeNull();
        }
    }

    // DNS-resolved private/link-local IP must also be blocked before sendRequest().
    $dnsClient = new SoapExecutorFakeClient(new Response(200));
    $psr17 = new HttpFactory();
    $privateResolver = new class() extends SoapHostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['169.254.169.254'];
        }
    };

    $dnsExecutor = (new SoapOperationExecutor(
        operationResolver: new SoapExecutorFakeResolver(soapExecutorResolvedOperation('1.1', 'https://rebind.example.com/soap')),
        requestBuilder: new SoapRequestBuilder($psr17, $psr17, new SoapExecutorMockEngine()),
        httpClient: $dnsClient,
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    ))->withHostResolver($privateResolver);

    expect(fn () => $dnsExecutor->execute(soapExecutorStep(), soapExecutorContext(), soapExecutorDocument(), 'exec-dns'))
        ->toThrow(SoapPolicyViolationException::class, '169.254.169.254');
    expect($dnsClient->lastRequest)->toBeNull();

    // SourcePolicy::withServer pointing at link-local is also enforced by the outbound guard.
    $policyClient = new SoapExecutorFakeClient(new Response(200));
    $policyExecutor = new SoapOperationExecutor(
        operationResolver: new SoapExecutorFakeResolver(soapExecutorResolvedOperation('1.1', 'https://billing.example.com/soap')),
        requestBuilder: new SoapRequestBuilder($psr17, $psr17, new SoapExecutorMockEngine()),
        httpClient: $policyClient,
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    );
    $ssrfPolicyContext = soapExecutorContext()->withActiveSourcePolicy(
        SourcePolicy::default()->withServer('http://169.254.169.254/soap'),
    );

    expect(fn () => $policyExecutor->execute(soapExecutorStep(), $ssrfPolicyContext, soapExecutorDocument(), 'exec-policy'))
        ->toThrow(SoapPolicyViolationException::class);
    expect($policyClient->lastRequest)->toBeNull();
});

test('it_wires_outputs_payload_source_policy_and_xsd_validation', function (): void {
    $wsdlPath = realpath(__DIR__.'/../fixtures/order-service.wsdl');
    expect($wsdlPath)->not->toBeFalse();

    $publicHostResolver = new class() extends SoapHostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    };

    $document = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info(title: 'Orders', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [
            new SourceDescription(name: 'orders', url: (string) $wsdlPath, type: SourceType::Wsdl),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
        specVersion: SpecVersion::V1_1,
    );

    $step = new Step(
        stepId: 'getOrder',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.orders.GetOrder'),
        flow: new StepFlow(),
        io: new StepIo(
            requestBody: new RequestBody(
                contentType: 'application/xml',
                payload: ['orderId' => '{$inputs.orderId}'],
            ),
            outputs: [
                'status' => new Selector('$response.body', "//*[local-name()='status']/text()", ExpressionType::XPath),
                'total' => new Expression("//*[local-name()='total']/text()"),
                'statusCode' => new Expression('$statusCode'),
                'traceId' => new Expression('$response.header.X-Order-Trace'),
                'protocol' => 'soap',
            ],
        ),
    );

    $context = (new WorkflowContext(
        definitionId: 'def_orders',
        inputs: ['orderId' => 'ORD-42'],
        workflowId: 'wf_orders',
        executionId: 'exec_orders',
    ))->withActiveSourcePolicy(
        SourcePolicy::default()
            ->withServer('https://{env}.soap.example/orders')
            ->withServerVariables(['env' => 'api'])
            ->withCredential('bearerAuth', Credential::bearer('soap-secret-token'))
            ->withHeader('X-Tenant', 'acme')
            ->withStrictValidation(true),
    );

    $validXml = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soapenv:Body><tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status><total>12.50</total></tns:GetOrderResponse></soapenv:Body>'
        .'</soapenv:Envelope>';

    $psr17 = new HttpFactory();
    $resolver = new WsdlOperationResolver(fetcher: new LocalFetcher(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true)), normalizer: new WsdlSourceNormalizer());
    $client = new SoapExecutorFakeClient(new Response(200, [
        'Content-Type' => 'text/xml; charset=utf-8',
        'X-Order-Trace' => 'tr-99',
    ], $validXml));

    $executor = (new SoapOperationExecutor(
        operationResolver: $resolver,
        requestBuilder: new SoapRequestBuilder($psr17, $psr17, ExpressionFacade::make(), new XPathReplacementTargetResolver()),
        httpClient: $client,
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    ))->withHostResolver($publicHostResolver)->withPolicy(SoapPolicy::default()->withAllowUnsafeClient(true));

    $outcome = $executor->execute($step, $context, $document, 'exec-orders-1');

    expect($client->lastRequest)->not->toBeNull()
        ->and((string) $client->lastRequest->getUri())->toBe('https://api.soap.example/orders')
        ->and($client->lastRequest->getHeaderLine('Authorization'))->toBe('Bearer soap-secret-token')
        ->and($client->lastRequest->getHeaderLine('X-Tenant'))->toBe('acme')
        ->and((string) $client->lastRequest->getBody())->toContain('<orderId>ORD-42</orderId>')
        ->and($outcome->isFailed())->toBeFalse()
        ->and($outcome->statusCode)->toBe(200)
        ->and($outcome->outputs)->toBe([
            'status' => 'paid',
            'total' => '12.50',
            'statusCode' => 200,
            'traceId' => 'tr-99',
            'protocol' => 'soap',
        ]);

    // Invalid XSD response (missing required <total> element) must fail XSD validation.
    $invalidXml = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soapenv:Body><tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status></tns:GetOrderResponse></soapenv:Body>'
        .'</soapenv:Envelope>';
    $invalidClient = new SoapExecutorFakeClient(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $invalidXml));
    $invalidExecutor = (new SoapOperationExecutor(
        operationResolver: $resolver,
        requestBuilder: new SoapRequestBuilder($psr17, $psr17, ExpressionFacade::make()),
        httpClient: $invalidClient,
        responseMapper: new SoapResponseTransferMapper(),
        faultMapper: new SoapFaultMapper(),
    ))->withHostResolver($publicHostResolver)->withPolicy(SoapPolicy::default()->withAllowUnsafeClient(true));

    expect(fn () => $invalidExecutor->execute($step, $context, $document, 'exec-orders-2'))
        ->toThrow(SchemaValidationException::class, "for step 'getOrder'");

    // Explicit withResponseValidator() validates even when strictValidation is unset, and StepFlow(strictValidation: false) disables it.
    $explicitExecutor = $invalidExecutor->withResponseValidator(new XsdResponseValidator($resolver));
    $noStrictContext = (new WorkflowContext('def_orders', ['orderId' => 'ORD-42'], [], [], 'wf_orders', 'exec_orders'))
        ->withActiveSourcePolicy(SourcePolicy::default()->withServer('https://soap.example/orders'));

    expect(fn () => $explicitExecutor->execute($step, $noStrictContext, $document, 'exec-orders-3'))
        ->toThrow(SchemaValidationException::class, "for step 'getOrder'");

    $optOutStep = new Step(
        stepId: 'getOrder',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.orders.GetOrder'),
        flow: new StepFlow(strictValidation: false),
        io: $step->io,
    );
    $optOutOutcome = $explicitExecutor->execute($optOutStep, $noStrictContext, $document, 'exec-orders-4');
    expect($optOutOutcome->isFailed())->toBeFalse()
        ->and($optOutOutcome->outputs['status'])->toBe('paid');
});

it('applies Basic, OAuth2, and ApiKey SourcePolicy credentials without overwriting explicit headers', function (): void {
    $responseBody = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><AddResponse xmlns="urn:calculator">8</AddResponse></soapenv:Body></soapenv:Envelope>';
    $publicHostResolver = new class() extends SoapHostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    };

    $cases = [
        'basic' => [
            SourcePolicy::default()->withServer('https://soap.example/calc')->withCredential('basicAuth', Credential::basic('alice', 's3cr3t')),
            'Authorization',
            'Basic '.base64_encode('alice:s3cr3t'),
        ],
        'oauth2' => [
            SourcePolicy::default()->withServer('https://soap.example/calc')->withCredential('oauth', Credential::oauth2('tok-9', 'MAC')),
            'Authorization',
            'MAC tok-9',
        ],
        'apiKey' => [
            SourcePolicy::default()->withServer('https://soap.example/calc')->withCredential('X-Api-Key', Credential::apiKey('key-123')),
            'X-Api-Key',
            'key-123',
        ],
        'explicit header wins over credential' => [
            SourcePolicy::default()
                ->withServer('https://soap.example/calc')
                ->withHeader('Authorization', 'Custom override')
                ->withCredential('bearerAuth', Credential::bearer('ignored')),
            'Authorization',
            'Custom override',
        ],
    ];

    foreach ($cases as [$policy, $header, $expected]) {
        $client = new SoapExecutorFakeClient(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $responseBody));
        $executor = soapExecutor($client, new SoapExecutorFakeResolver(soapExecutorResolvedOperation('1.1', 'https://soap.example/calc')))
            ->withHostResolver($publicHostResolver);

        $executor->execute(
            soapExecutorStep([new Parameter('a', null, 1)]),
            soapExecutorContext()->withActiveSourcePolicy($policy),
            soapExecutorDocument(),
            'exec-cred',
        );

        expect($client->lastRequest?->getHeaderLine($header))->toBe($expected);
    }
});
