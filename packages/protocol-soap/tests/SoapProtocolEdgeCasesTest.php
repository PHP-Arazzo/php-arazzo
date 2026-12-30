<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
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
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Soap\Exceptions\InvalidWsdlDocumentException;
use Alama\Arazzo\Protocol\Soap\Execution\SoapRequestBuilder;
use Alama\Arazzo\Protocol\Soap\Execution\WsdlOperationResolver;
use Alama\Arazzo\Protocol\Soap\Normalizer\WsdlDomReader;
use Alama\Arazzo\Protocol\Soap\Normalizer\WsdlSourceNormalizer;
use Alama\Arazzo\Protocol\Soap\Plugins\ValidationRule\WsdlStepRule;
use Alama\Arazzo\Protocol\Soap\Resolver\XPathReplacementTargetResolver;
use Alama\Arazzo\Tests\Support\Fx;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\RequestInterface;

function edgeSoapDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.2.0',
        info: new Info(title: 'Edge', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [
            new SourceDescription(name: 'calc', url: 'https://calc.example/service.wsdl', type: SourceType::Wsdl),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );
}

function edgeSoapResolved(string $version, ?string $action): ResolvedOperation
{
    $headers = ['Content-Type' => ['value' => $version === '1.2' ? 'application/soap+xml; charset=utf-8' : 'text/xml; charset=utf-8']];
    if ($action !== null) {
        $headers['SOAPAction'] = ['value' => $action];
    }

    return new ResolvedOperation(
        source: new SourceDescription(name: 'calc', url: 'https://calc.example/service.wsdl', type: SourceType::Wsdl),
        normalized: new NormalizedOpenApiOperation(
            path: 'Add',
            method: 'POST',
            resolvedServerUrl: 'https://calc.example/soap',
            headerParameters: $headers,
            requestBodies: ['application/xml' => [
                'soapVersion' => $version,
                'namespace' => 'urn:calc',
            ]],
        ),
        operationName: 'Add',
    );
}

function edgeSoapRequest(string $version = '1.1', ?string $action = 'urn:calc:Add', ?string $override = null): RequestInterface
{
    $factory = new HttpFactory();
    $builder = new SoapRequestBuilder($factory, $factory, Expression::make());
    $parameters = $override !== null ? [new Parameter(name: 'soapAction', in: null, value: $override)] : [];
    $step = new Step(
        stepId: 'call',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.calc.Add'),
        flow: new StepFlow(),
        io: new StepIo(parameters: $parameters),
    );
    $context = new WorkflowContext(
        definitionId: 'def',
        inputs: [],
        workflowId: 'wf',
        executionId: 'exec',
    );

    return $builder->build($step, $context, edgeSoapDocument(), edgeSoapResolved($version, $action), 'exec-1');
}

/**
 * @return array{ArazzoDocument, Step}
 */
function edgeResolverStep(string $sourceName, string $url, string $operation): array
{
    $document = new ArazzoDocument(
        arazzo: '1.2.0',
        info: new Info(title: 'WSDL', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [
            new SourceDescription(name: $sourceName, url: $url, type: SourceType::Wsdl),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );
    $step = new Step(
        stepId: 'op',
        description: null,
        target: StepTarget::wsdl('$sourceDescriptions.'.$sourceName.'.'.$operation),
        flow: new StepFlow(),
        io: new StepIo(),
    );

    return [$document, $step];
}

it('quotes SOAP 1.1 SOAPAction headers per spec', function (): void {
    expect(edgeSoapRequest()->getHeaderLine('SOAPAction'))->toBe('"urn:calc:Add"');
});

it('does not double-quote an already-quoted SOAP 1.1 SOAPAction', function (): void {
    $request = edgeSoapRequest(override: '"urn:calc:Quoted"');

    expect($request->getHeaderLine('SOAPAction'))->toBe('"urn:calc:Quoted"');
});

it('sends an empty quoted SOAP 1.1 SOAPAction when no action is declared', function (): void {
    expect(edgeSoapRequest(action: null)->getHeaderLine('SOAPAction'))->toBe('""')
        ->and(edgeSoapRequest(action: '   ')->getHeaderLine('SOAPAction'))->toBe('""')
        ->and(edgeSoapRequest(action: '""')->getHeaderLine('SOAPAction'))->toBe('""');
});

it('sanitizes CRLF from SOAPAction to prevent header injection', function (): void {
    $request = edgeSoapRequest(override: "urn:calc:Add\r\nX-Injected: yes");

    expect($request->getHeaderLine('SOAPAction'))->toBe('"urn:calc:AddX-Injected: yes"')
        ->and($request->hasHeader('X-Injected'))->toBeFalse();
});

it('puts a quoted action parameter on SOAP 1.2 Content-Type and omits the SOAPAction header', function (): void {
    $request = edgeSoapRequest('1.2', 'urn:calc:Add');

    expect($request->getHeaderLine('Content-Type'))->toBe('application/soap+xml; charset=utf-8; action="urn:calc:Add"')
        ->and($request->hasHeader('SOAPAction'))->toBeFalse();
});

it('does not double-quote SOAP 1.2 action and omits it when empty', function (): void {
    expect(edgeSoapRequest('1.2', '"urn:calc:Add"')->getHeaderLine('Content-Type'))
        ->toBe('application/soap+xml; charset=utf-8; action="urn:calc:Add"')
        ->and(edgeSoapRequest('1.2', null)->getHeaderLine('Content-Type'))
        ->toBe('application/soap+xml; charset=utf-8')
        ->and(edgeSoapRequest('1.2', '   ')->getHeaderLine('Content-Type'))
        ->toBe('application/soap+xml; charset=utf-8');
});

it('clears libxml errors and restores previous internal error state after malformed WSDL', function (): void {
    $initial = libxml_use_internal_errors(false);
    libxml_clear_errors();

    try {
        $reader = new WsdlDomReader();

        expect(fn () => $reader->parse('<definitions><unclosed>'))->toThrow(InvalidWsdlDocumentException::class)
            ->and(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeFalse();

        $valid = $reader->parse('<definitions xmlns="http://schemas.xmlsoap.org/wsdl/"/>');

        expect($valid)->toBeInstanceOf(DOMDocument::class)
            ->and(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeFalse();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($initial);
    }
});

it('restores an enabled libxml internal error state after a malformed parse', function (): void {
    $initial = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        $reader = new WsdlDomReader();

        expect(fn () => $reader->parse('<definitions><unclosed>'))->toThrow(InvalidWsdlDocumentException::class)
            ->and(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($initial);
    }
});

it('clears libxml errors from XPath replacement resolution', function (): void {
    $initial = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        $dom = new DOMDocument();
        $dom->loadXML('<root/>');
        (new XPathReplacementTargetResolver())->resolve($dom, '//[', 'x');

        expect(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($initial);
    }
});

it('validates braced and unbraced WSDL operationName references in mixed documents', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('plain', null, null, null, operationName: 'GetPet'),
            Fx::step('dotted', null, null, null, operationName: '$sourceDescriptions.calc.GetPet'),
            Fx::step('braced', null, null, null, operationName: '{$sourceDescriptions.calc.url}#GetPet'),
            Fx::step('rest', '$sourceDescriptions.api.getPet'),
            Fx::step('rest-path', null, '{$sourceDescriptions.api.url}#/paths/pets/get'),
        ])],
        sources: [
            new SourceDescription('api', '/api.yaml', SourceType::Openapi),
            new SourceDescription('calc', '/calc.wsdl', SourceType::Wsdl),
        ],
    );
    $known = KnownOperations::none()
        ->withSource('calc', ['GetPet'])
        ->withSource('api', ['getPet']);
    $errors = new ErrorCollector();

    (new WsdlStepRule(Expression::make()))->check($document, SymbolTable::build($document, $known), $errors);

    // 'plain' is ambiguous with two non-arazzo sources and should be rejected;
    // the qualified WSDL and OpenAPI steps pass without false positives.
    expect($errors->errors())->toHaveCount(1)
        ->and($errors->errors()[0]->code)->toBe('step.wsdl_step')
        ->and($errors->errors()[0]->message)->toContain('plain');
});

it('reports clear errors for empty, malformed, unknown and non-wsdl operationName references', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('empty', null, null, null, operationName: ''),
            Fx::step('malformed', null, null, null, operationName: '{$sourceDescriptions.calc.url}#'),
            Fx::step('unknown', null, null, null, operationName: '{$sourceDescriptions.missing.url}#GetPet'),
            Fx::step('nonwsdl', null, null, null, operationName: '{$sourceDescriptions.api.url}#getPet'),
            Fx::step('unresolved', null, null, null, operationName: '{$sourceDescriptions.calc.url}#MissingOp'),
        ])],
        sources: [
            new SourceDescription('api', '/api.yaml', SourceType::Openapi),
            new SourceDescription('calc', '/calc.wsdl', SourceType::Wsdl),
        ],
    );
    $known = KnownOperations::none()->withSource('calc', ['GetPet']);
    $errors = new ErrorCollector();

    (new WsdlStepRule(Expression::make()))->check($document, SymbolTable::build($document, $known), $errors);

    expect($errors->errors())->toHaveCount(5);
    foreach ($errors->errors() as $error) {
        expect($error->code)->toBe('step.wsdl_step');
    }

    expect($errors->errors()[0]->message)->toContain('empty')
        ->and($errors->errors()[1]->message)->toContain('malformed')
        ->and($errors->errors()[2]->message)->toContain('missing')
        ->and($errors->errors()[3]->message)->toContain('wsdl')
        ->and($errors->errors()[4]->path)->toBe('/workflows/0/steps/4/operationName')
        ->and($errors->errors()[4]->message)->toContain('MissingOp');
});

it('caches parsed WSDL operations by canonical URI without cross-source collisions', function (): void {
    $calculator = (string) realpath(__DIR__.'/fixtures/calculator.wsdl');
    $orders = (string) realpath(__DIR__.'/fixtures/order-service.wsdl');
    $cwd = getcwd() ?: '';
    $relative = str_starts_with($calculator, rtrim($cwd, '/').'/')
        ? substr($calculator, strlen(rtrim($cwd, '/')) + 1)
        : $calculator;

    $fetcher = new class() implements SourceFetcherInterface
    {
        /** @var list<string> */
        public array $calls = [];

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls[] = $urlOrPath;
            if (str_starts_with($urlOrPath, 'file://')) {
                $path = rawurldecode((string) parse_url($urlOrPath, PHP_URL_PATH));
            } else {
                $path = str_starts_with($urlOrPath, '/') ? $urlOrPath : rtrim($basePath, '/').'/'.$urlOrPath;
            }
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('Missing test WSDL: '.$path);
            }

            return $content;
        }
    };
    $resolver = new WsdlOperationResolver($fetcher, new WsdlSourceNormalizer());

    [$absoluteDoc, $absoluteStep] = edgeResolverStep('calc', $calculator, 'Add');
    [$relativeDoc, $relativeStep] = edgeResolverStep('calc', $relative, 'Add');
    [$dotDoc, $dotStep] = edgeResolverStep('calc', dirname($calculator).'/../fixtures/calculator.wsdl', 'Add');
    [$fileDoc, $fileStep] = edgeResolverStep('calc', 'file://'.$calculator, 'Add');
    [$aliasDoc, $aliasStep] = edgeResolverStep('alias', $calculator, 'Add');

    $first = $resolver->resolve($absoluteStep, $absoluteDoc);
    $second = $resolver->resolve($relativeStep, $relativeDoc);
    $third = $resolver->resolve($dotStep, $dotDoc);
    $fourth = $resolver->resolve($fileStep, $fileDoc);
    $alias = $resolver->resolve($aliasStep, $aliasDoc);

    expect($fetcher->calls)->toHaveCount(1)
        ->and($first->operationName)->toBe('Add')
        ->and($second->operationName)->toBe('Add')
        ->and($third->operationName)->toBe('Add')
        ->and($fourth->operationName)->toBe('Add')
        ->and($alias->source->name)->toBe('alias');

    [$ordersDoc, $placeStep] = edgeResolverStep('orders', $orders, 'PlaceOrder');
    [$ordersDoc2, $getStep] = edgeResolverStep('orders', $orders, 'GetOrder');
    $place = $resolver->resolve($placeStep, $ordersDoc);
    $get = $resolver->resolve($getStep, $ordersDoc2);

    expect($fetcher->calls)->toHaveCount(2)
        ->and($place->operationName)->toBe('PlaceOrder')
        ->and($place->normalized->resolvedServerUrl)->toBe('https://orders.example.test/soap')
        ->and($get->operationName)->toBe('GetOrder');
});

it('fixes soap action quoting, libxml cleanup, rule validation, and resolver caching', function (): void {
    expect(edgeSoapRequest()->getHeaderLine('SOAPAction'))->toBe('"urn:calc:Add"')
        ->and(edgeSoapRequest('1.2')->getHeaderLine('Content-Type'))
        ->toBe('application/soap+xml; charset=utf-8; action="urn:calc:Add"');

    $initial = libxml_use_internal_errors(false);
    libxml_clear_errors();
    try {
        $reader = new WsdlDomReader();
        expect(fn () => $reader->parse('<definitions><unclosed>'))->toThrow(InvalidWsdlDocumentException::class)
            ->and(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeFalse();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($initial);
    }

    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', null, null, null, operationName: '{$sourceDescriptions.calc.url}#GetPet')])],
        sources: [new SourceDescription('calc', '/calc.wsdl', SourceType::Wsdl)],
    );
    $errors = new ErrorCollector();
    (new WsdlStepRule(Expression::make()))->check($document, SymbolTable::build($document), $errors);
    expect($errors->errors())->toBeEmpty();
});
