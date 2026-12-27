<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Soap\Execution;

use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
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
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Soap\Execution\SoapRequestBuilder;
use Alama\Arazzo\Protocol\Soap\Resolver\XPathReplacementTargetResolver;
use GuzzleHttp\Psr7\HttpFactory;

function soapBuilderDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info(title: 'Billing', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [
            new SourceDescription(name: 'billing', url: 'https://billing.example.com/service.wsdl', type: SourceType::Wsdl),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );
}

function soapBuilderResolved(?string $serverUrl = 'https://billing.example.com/soap'): ResolvedOperation
{
    return new ResolvedOperation(
        source: new SourceDescription(name: 'billing', url: 'https://billing.example.com/service.wsdl', type: SourceType::Wsdl),
        normalized: new NormalizedOpenApiOperation(
            path: 'Charge',
            method: 'POST',
            resolvedServerUrl: $serverUrl,
            headerParameters: [
                'SOAPAction' => ['value' => 'urn:billing:Charge'],
            ],
            requestBodies: ['application/xml' => [
                'soapVersion' => '1.1',
                'namespace' => 'urn:billing',
            ]],
        ),
        operationName: 'Charge',
    );
}

test('it_ignores_step_parameter_url_overrides', function (): void {
    $httpFactory = new HttpFactory();
    $builder = new SoapRequestBuilder($httpFactory, $httpFactory, Expression::make());
    $document = soapBuilderDocument();
    $resolved = soapBuilderResolved('https://billing.example.com/soap');

    $urlStep = new Step(
        stepId: 'callSoapUrl',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.billing.Charge'),
        flow: new StepFlow(),
        io: new StepIo(parameters: [
            new Parameter(name: 'url', in: null, value: '{$inputs.attackerUrl}'),
            new Parameter(name: 'amount', in: null, value: 42),
        ]),
    );

    $locationStep = new Step(
        stepId: 'callSoapLocation',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.billing.Charge'),
        flow: new StepFlow(),
        io: new StepIo(parameters: [
            new Parameter(name: 'location', in: null, value: 'http://169.254.169.254/latest/meta-data/'),
            new Parameter(name: 'amount', in: null, value: 42),
        ]),
    );

    $context = new WorkflowContext(
        definitionId: 'def_1',
        inputs: ['attackerUrl' => 'http://169.254.169.254/latest/meta-data/'],
        workflowId: 'wf_1',
        executionId: 'exec_1',
    );

    $urlRequest = $builder->build($urlStep, $context, $document, $resolved, 'exec-1');
    $locationRequest = $builder->build($locationStep, $context, $document, $resolved, 'exec-2');

    expect((string) $urlRequest->getUri())->toBe('https://billing.example.com/soap')
        ->and((string) $locationRequest->getUri())->toBe('https://billing.example.com/soap')
        ->and((string) $urlRequest->getBody())->toContain('<amount>42</amount>');
});

it('derives the SOAP endpoint from explicit SourcePolicy::server() ahead of WSDL location and ignores url/location parameters', function (): void {
    $httpFactory = new HttpFactory();
    $builder = new SoapRequestBuilder($httpFactory, $httpFactory, Expression::make());
    $document = soapBuilderDocument();
    $resolved = soapBuilderResolved('https://billing.example.com/soap');

    $step = new Step(
        stepId: 'callSoapPolicyServer',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.billing.Charge'),
        flow: new StepFlow(),
        io: new StepIo(parameters: [
            new Parameter(name: 'url', in: null, value: 'http://169.254.169.254/latest/meta-data/'),
            new Parameter(name: 'location', in: null, value: 'http://127.0.0.1:9000/steal'),
            new Parameter(name: 'amount', in: null, value: 99),
        ]),
    );

    $context = (new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1'))
        ->withActiveSourcePolicy(
            SourcePolicy::default()
                ->withServer('https://{env}.billing.example.com/v2/soap')
                ->withServerVariables(['env' => 'staging']),
        );

    $request = $builder->build($step, $context, $document, $resolved, 'exec-3');

    expect((string) $request->getUri())->toBe('https://staging.billing.example.com/v2/soap')
        ->and((string) $request->getBody())->toContain('<amount>99</amount>');
});

it('wires requestBody.payload arrays, expression payloads, raw XML payloads, and SourcePolicy server variables', function (): void {
    $httpFactory = new HttpFactory();
    $builder = new SoapRequestBuilder(
        $httpFactory,
        $httpFactory,
        Expression::make(),
        new XPathReplacementTargetResolver(),
    );
    $document = soapBuilderDocument();
    $resolved = soapBuilderResolved('https://{region}.billing.example/soap');

    $context = (new WorkflowContext(
        definitionId: 'def_1',
        inputs: [
            'amount' => 150,
            'tags' => ['alpha', 'beta'],
            'dynamicPayload' => ['amount' => 300, 'currency' => 'USD'],
            'attrVal' => 'a & b < c',
        ],
        workflowId: 'wf_1',
        executionId: 'exec_1',
    ))->withActiveSourcePolicy(
        SourcePolicy::default()->withServerVariables(['region' => 'eu']),
    );

    // 1. Array payload merges with step parameters (payload overrides same key) and serializes lists.
    $arrayPayloadStep = new Step(
        stepId: 'chargePayload',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.billing.Charge'),
        flow: new StepFlow(),
        io: new StepIo(
            parameters: [
                new Parameter(name: 'amount', in: null, value: 10),
                new Parameter(name: 'note', in: null, value: 'from-param'),
            ],
            requestBody: new RequestBody(
                contentType: 'application/xml',
                payload: [
                    'amount' => '$inputs.amount',
                    'tags' => '$inputs.tags',
                ],
            ),
        ),
    );

    $arrayRequest = $builder->build($arrayPayloadStep, $context, $document, $resolved, 'exec-payload-1');
    expect((string) $arrayRequest->getUri())->toBe('https://eu.billing.example/soap')
        ->and((string) $arrayRequest->getBody())
        ->toContain('<amount>150</amount>')
        ->toContain('<note>from-param</note>')
        ->toContain('<tags>alpha</tags><tags>beta</tags>');

    // 2. Expression string payload resolving to an array.
    $exprPayloadStep = new Step(
        stepId: 'chargeExprPayload',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.billing.Charge'),
        flow: new StepFlow(),
        io: new StepIo(
            requestBody: new RequestBody(
                contentType: 'application/xml',
                payload: '$inputs.dynamicPayload',
            ),
        ),
    );

    $exprRequest = $builder->build($exprPayloadStep, $context, $document, $resolved, 'exec-payload-2');
    expect((string) $exprRequest->getBody())
        ->toContain('<amount>300</amount>')
        ->toContain('<currency>USD</currency>');

    // 3. Raw XML string payload with embedded expression and XPath attribute replacement containing &.
    $xmlPayloadStep = new Step(
        stepId: 'chargeXmlPayload',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.billing.Charge'),
        flow: new StepFlow(),
        io: new StepIo(
            requestBody: new RequestBody(
                contentType: 'application/xml',
                payload: '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><tns:Charge xmlns:tns="urn:billing" ref="old"><amount>{$inputs.amount}</amount></tns:Charge></soapenv:Body></soapenv:Envelope>',
                replacements: [
                    new PayloadReplacement(
                        target: "//*[local-name()='Charge']/@ref",
                        value: '$inputs.attrVal',
                        targetSelectorType: 'xpath',
                    ),
                ],
            ),
        ),
    );

    $xmlRequest = $builder->build($xmlPayloadStep, $context, $document, $resolved, 'exec-payload-3');
    expect((string) $xmlRequest->getBody())
        ->toContain('ref="a &amp; b &lt; c"')
        ->toContain('<amount>150</amount>');
});
