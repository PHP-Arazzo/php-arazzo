<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolPolicies;
use Alama\Arazzo\Contracts\Composition\SourceContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapExecutionException;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapPolicyViolationException;
use Alama\Arazzo\Protocol\Soap\Plugins\Protocol\SoapProtocolExtension;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransfer;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class SoapIntegrationClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $bodies = [];

    /**
     * @param  list<ResponseInterface>  $responses
     */
    public function __construct(private array $responses = []) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $this->bodies[] = (string) $request->getBody();

        return array_shift($this->responses) ?? new Response(200, ['Content-Type' => 'text/xml'], '');
    }
}

function soapIntegrationContext(ClientInterface $client, array $wsdlFiles): ProtocolContext
{
    $factory = new HttpFactory();
    $fetcher = new class($wsdlFiles) implements SourceFetcherInterface, SourceResolverInterface
    {
        /** @param array<string, string> $files */
        public function __construct(private readonly array $files) {}

        public function fetch(string $urlOrPath, string $basePath = ''): string
        {
            if (isset($this->files[$urlOrPath])) {
                return $this->files[$urlOrPath];
            }

            if (is_file($urlOrPath)) {
                return (string) file_get_contents($urlOrPath);
            }

            throw new RuntimeException("Missing WSDL {$urlOrPath}");
        }

        public function resolve(SourceDescription $source, string $basePath = ''): SourceDocument
        {
            throw new RuntimeException('Not used by WSDL fetcher.');
        }
    };

    return new ProtocolContext(
        expression: Expression::make(),
        sources: new SourceContext(resolver: $fetcher, fetcher: $fetcher),
        transport: TransportContext::fromPsrClient($client, $factory),
        observability: ObservabilityContext::make(),
    );
}

it('executes WSDL 1.1 SOAP 1.1 operation end-to-end with SOAP headers, body params, XML unwrapping, and XPath evaluation', function (): void {
    $wsdlPath = realpath(__DIR__.'/../fixtures/calculator.wsdl');
    expect($wsdlPath)->not->toBeFalse();

    $soapResponseXml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
          <soap:Header>
            <ns:TraceId xmlns:ns="urn:calculator">trace-soap-88</ns:TraceId>
          </soap:Header>
          <soap:Body>
            <ns:AddResponse xmlns:ns="urn:calculator">
              <ns:result>42</ns:result>
            </ns:AddResponse>
          </soap:Body>
        </soap:Envelope>
        XML;

    $client = new SoapIntegrationClient([
        new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapResponseXml),
    ]);

    $ctx = soapIntegrationContext($client, [])->withPolicies(
        ProtocolPolicies::empty()->with(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true)),
    );
    $bindings = (new SoapProtocolExtension())->register($ctx, new ProtocolBindings());
    $executor = $bindings->executors[0];

    $doc = Document::make()->loadFromYaml(<<<YAML
        arazzo: "1.2.0"
        info: { title: SOAP 1.1 Integration, version: "1.0" }
        sourceDescriptions:
          - { name: calc, url: {$wsdlPath}, type: wsdl }
        workflows:
          - workflowId: addFlow
            steps:
              - stepId: addStep
                operationName: "\$sourceDescriptions.calc.Add"
                parameters:
                  - { name: a, value: "\$inputs.left" }
                  - { name: b, value: "\$inputs.right" }
                  - { name: AuthToken, in: header, value: "tok-soap-1" }
                successCriteria:
                  - { condition: "\$statusCode == 200" }
                  - { context: "\$response.body", condition: "//*[local-name()='result'] = 42", type: xpath }
              - stepId: missingOp
                operationName: "\$sourceDescriptions.calc.DoesNotExist"
        YAML);

    $steps = $doc->firstWorkflow()->steps->all();

    // Preflight succeeds for known WSDL operation and fails for missing operation with zero HTTP calls.
    $executor->preflight($steps[0], $doc);
    expect(fn () => $executor->preflight($steps[1], $doc))->toThrow(SoapExecutionException::class);
    expect($client->requests)->toBeEmpty();

    $wfContext = new WorkflowContext('def-soap', ['left' => 19, 'right' => 23], [], [], 'addFlow', 'exec-soap-1');
    $outcome = $executor->execute($steps[0], $wfContext, $doc, 'exec-soap-1');

    expect($outcome->isFailed())->toBeFalse()
        ->and($outcome->statusCode)->toBe(200)
        ->and($outcome->responseBody['transfer'] ?? null)->toBeInstanceOf(SoapResponseTransfer::class)
        ->and($client->requests)->toHaveCount(1)
        ->and((string) $client->requests[0]->getUri())->toBe('http://localhost:8080/soap/calculator')
        ->and($client->requests[0]->getHeaderLine('Content-Type'))->toContain('text/xml')
        ->and($client->bodies[0])->toContain('http://schemas.xmlsoap.org/soap/envelope/')
        ->and($client->bodies[0])->toContain('<a>19</a>')
        ->and($client->bodies[0])->toContain('<b>23</b>');

    // Verify XPath criteria and XPath selector evaluate cleanly against SoapResponseTransfer.
    $expr = Expression::make();
    $postCtx = new WorkflowContext(
        definitionId: 'def-soap',
        steps: [
            'addStep' => [
                'response' => [
                    'statusCode' => $outcome->statusCode,
                    'headers' => $outcome->responseHeaders,
                    'body' => $outcome->responseBody['transfer'],
                ],
            ],
        ],
    );

    expect($expr->evaluateSuccessCriteria($steps[0], $postCtx))->toBeTrue()
        ->and($expr->evaluateSelector(
            new Selector('$response.body', "//*[local-name()='result']/text()", ExpressionType::XPath),
            new EvaluationContext($postCtx, 'addStep'),
        ))->toBe('42');
});

it('supports SOAP 1.2 binding envelopes and maps SOAP Fault responses to failed outcomes with fault metadata', function (): void {
    $soap12Wsdl = <<<'WSDL'
        <?xml version="1.0" encoding="UTF-8"?>
        <definitions xmlns="http://schemas.xmlsoap.org/wsdl/"
                     xmlns:soap12="http://schemas.xmlsoap.org/wsdl/soap12/"
                     xmlns:tns="urn:billing12"
                     xmlns:xsd="http://www.w3.org/2001/XMLSchema"
                     targetNamespace="urn:billing12">
          <message name="ChargeInput">
            <part name="amount" type="xsd:int"/>
          </message>
          <message name="ChargeOutput">
            <part name="status" type="xsd:string"/>
          </message>
          <portType name="BillingPortType">
            <operation name="Charge">
              <input message="tns:ChargeInput"/>
              <output message="tns:ChargeOutput"/>
            </operation>
          </portType>
          <binding name="BillingSoap12Binding" type="tns:BillingPortType">
            <soap12:binding style="document" transport="http://schemas.xmlsoap.org/soap/http"/>
            <operation name="Charge">
              <soap12:operation soapAction="urn:billing12#Charge"/>
              <input><soap12:body use="literal"/></input>
              <output><soap12:body use="literal"/></output>
            </operation>
          </binding>
          <service name="BillingService">
            <port name="BillingPort" binding="tns:BillingSoap12Binding">
              <soap12:address location="https://billing.example/soap12"/>
            </port>
          </service>
        </definitions>
        WSDL;

    $soap12Ok = '<?xml version="1.0" encoding="UTF-8"?><env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope"><env:Body><ChargeResponse xmlns="urn:billing12"><status>PAID</status></ChargeResponse></env:Body></env:Envelope>';
    $soap12Fault = '<?xml version="1.0" encoding="UTF-8"?><env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope"><env:Body><env:Fault><env:Code><env:Value>env:Sender</env:Value></env:Code><env:Reason><env:Text xml:lang="en">Insufficient funds</env:Text></env:Reason></env:Fault></env:Body></env:Envelope>';

    $client = new SoapIntegrationClient([
        new Response(200, ['Content-Type' => 'application/soap+xml; charset=utf-8'], $soap12Ok),
        new Response(200, ['Content-Type' => 'application/soap+xml; charset=utf-8'], $soap12Fault),
        new Response(500, ['Content-Type' => 'application/soap+xml; charset=utf-8'], $soap12Fault),
        new Response(400, ['Content-Type' => 'application/soap+xml; charset=utf-8'], $soap12Fault),
    ]);

    $ctx = soapIntegrationContext($client, ['mem://billing12.wsdl' => $soap12Wsdl])->withPolicies(
        ProtocolPolicies::empty()->with(SoapPolicy::default()->withAllowUnsafeClient(true)),
    );
    $bindings = (new SoapProtocolExtension())->register($ctx, new ProtocolBindings());
    $executor = $bindings->executors[0];

    $doc = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.2.0"
        info: { title: SOAP 1.2 Integration, version: "1.0" }
        sourceDescriptions:
          - { name: billing, url: "mem://billing12.wsdl", type: wsdl }
        workflows:
          - workflowId: chargeFlow
            steps:
              - stepId: charge
                operationName: "$sourceDescriptions.billing.Charge"
                parameters:
                  - { name: amount, value: 99 }
        YAML);

    $step = $doc->firstWorkflow()->firstStep();
    $wfContext = new WorkflowContext('def-s12', [], [], [], 'chargeFlow', 'exec-s12');

    // 1. SOAP 1.2 success uses SOAP 1.2 namespace and application/soap+xml content-type.
    $ok = $executor->execute($step, $wfContext, $doc, 'exec-s12-1');
    expect($ok->isFailed())->toBeFalse()
        ->and($client->requests[0]->getHeaderLine('Content-Type'))->toContain('application/soap+xml')
        ->and($client->bodies[0])->toContain('http://www.w3.org/2003/05/soap-envelope')
        ->and($client->bodies[0])->toContain('<amount>99</amount>');

    // 2. SOAP 1.2 Fault (HTTP 200) maps to a failed outcome carrying faultcode and faultstring.
    $fault = $executor->execute($step, $wfContext, $doc, 'exec-s12-2');
    $faultTransfer = $fault->responseBody['transfer'] ?? null;
    expect($fault->isFailed())->toBeTrue()
        ->and($faultTransfer)->toBeInstanceOf(SoapResponseTransfer::class)
        ->and($faultTransfer->meta()['soap.faultstring'] ?? '')->toContain('Insufficient funds')
        ->and($faultTransfer->meta()['soap.faultcode'] ?? '')->toContain('Sender');

    // 3. SOAP 1.2 Fault on HTTP 500 (SOAP 1.2 §7.5.1.2) maps to a soap-fault outcome with fault metadata and an xml view.
    $httpFault = $executor->execute($step, $wfContext, $doc, 'exec-s12-3');
    $httpFaultTransfer = $httpFault->responseBody['transfer'] ?? null;
    expect($httpFault->isFailed())->toBeTrue()
        ->and($httpFault->statusCode)->toBe(500)
        ->and($httpFault->failureCategory)->toBe('soap-fault')
        ->and($httpFaultTransfer)->toBeInstanceOf(SoapResponseTransfer::class)
        ->and($httpFaultTransfer->hasView('xml'))->toBeTrue()
        ->and($httpFaultTransfer->meta())->not->toHaveKey('error')
        ->and($httpFaultTransfer->meta()['soap.faultcode'] ?? '')->toBe('env:Sender')
        ->and($httpFaultTransfer->meta()['soap.faultstring'] ?? '')->toBe('Insufficient funds');

    // 4. SOAP 1.2 Sender Fault on HTTP 400 exposes its xml view to $response.body XPath selectors.
    $http400Fault = $executor->execute($step, $wfContext, $doc, 'exec-s12-4');
    $http400Transfer = $http400Fault->responseBody['transfer'] ?? null;
    expect($http400Fault->isFailed())->toBeTrue()
        ->and($http400Fault->statusCode)->toBe(400)
        ->and($http400Fault->failureCategory)->toBe('soap-fault')
        ->and($http400Transfer)->toBeInstanceOf(SoapResponseTransfer::class)
        ->and($http400Transfer->hasView('xml'))->toBeTrue();

    $faultCtx = new WorkflowContext(
        definitionId: 'def-s12',
        steps: [
            'charge' => [
                'response' => [
                    'statusCode' => $http400Fault->statusCode,
                    'headers' => $http400Fault->responseHeaders,
                    'body' => $http400Transfer,
                ],
            ],
        ],
    );

    expect(Expression::make()->evaluateSelector(
        new Selector('$response.body', "//*[local-name()='Text']/text()", ExpressionType::XPath),
        new EvaluationContext($faultCtx, 'charge'),
    ))->toBe('Insufficient funds');
});

it('blocks localhost WSDL targets by default in SoapProtocolExtension and honours explicit extension policy opt-in', function (): void {
    $wsdlPath = realpath(__DIR__.'/../fixtures/calculator.wsdl');
    expect($wsdlPath)->not->toBeFalse();

    $soapOk = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>3</result></AddResponse></soap:Body></soap:Envelope>';
    $client = new SoapIntegrationClient([
        new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapOk),
    ]);

    $doc = Document::make()->loadFromYaml(<<<YAML
        arazzo: "1.2.0"
        info: { title: Default SOAP Guard, version: "1.0" }
        sourceDescriptions:
          - { name: calc, url: {$wsdlPath}, type: wsdl }
        workflows:
          - workflowId: addFlow
            steps:
              - stepId: addStep
                operationName: "\$sourceDescriptions.calc.Add"
                parameters: [{ name: a, value: 1 }, { name: b, value: 2 }]
        YAML);

    $step = $doc->firstWorkflow()->firstStep();
    $wfContext = new WorkflowContext('def-guard', [], [], [], 'addFlow', 'exec-guard');

    $defaultBindings = (new SoapProtocolExtension())->register(soapIntegrationContext($client, []), new ProtocolBindings());
    expect(fn () => $defaultBindings->executors[0]->execute($step, $wfContext, $doc, 'exec-guard'))
        ->toThrow(SoapPolicyViolationException::class);
    expect($client->requests)->toBeEmpty();

    $optInBindings = (new SoapProtocolExtension())
        ->withPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
        ->register(soapIntegrationContext($client, []), new ProtocolBindings());
    $outcome = $optInBindings->executors[0]->execute($step, $wfContext, $doc, 'exec-guard-2');

    expect($outcome->isFailed())->toBeFalse()
        ->and($client->requests)->toHaveCount(1);
});
