<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Data\SourceResolution;
use Alama\Arazzo\Contracts\Data\SourceResolutionCollection;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\Severity;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Document\Parser\DecodePolicy;
use Alama\Arazzo\Document\Parser\Exceptions\LoaderException;

it('loads, parses, and validates Arazzo 1.0, 1.1, and 1.2 documents with reusable components and multi-protocol sources', function (): void {
    $document = Document::make();

    // 1. Arazzo 1.0.0 with reusable components ($components.parameters, successActions, failureActions).
    $v10 = $document->loadFromYaml(<<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Petstore 1.0 Reusable Components
          version: "1.0.0"
        sourceDescriptions:
          - name: pets
            url: https://api.example.com/openapi.yaml
            type: openapi
        workflows:
          - workflowId: adoptPet
            inputs:
              type: object
              required: [petId]
              properties:
                petId:
                  type: string
            steps:
              - stepId: getPet
                operationId: "$sourceDescriptions.pets.getPetById"
                parameters:
                  - reference: "$components.parameters.traceHeader"
                  - name: petId
                    in: path
                    value: "$inputs.petId"
                successCriteria:
                  - condition: "$statusCode == 200"
                onSuccess:
                  - reference: "$components.successActions.finishFlow"
                onFailure:
                  - reference: "$components.failureActions.retryOnce"
                outputs:
                  petName: "$response.body#/name"
            outputs:
              adoptedName: "$steps.getPet.outputs.petName"
        components:
          parameters:
            traceHeader:
              name: X-Trace-Id
              in: header
              value: "trace-123"
          successActions:
            finishFlow:
              name: finish
              type: end
          failureActions:
            retryOnce:
              name: retry
              type: retry
              retryLimit: 1
        YAML);

    $knownV10 = KnownOperations::none()->withSource('pets', ['getPetById']);
    $resolutionsV10 = SourceResolutionCollection::fromArray([
        SourceResolution::valid('pets', 'https://api.example.com/openapi.yaml', SourceType::Openapi),
    ]);

    expect($v10->specVersion)->toBe(SpecVersion::V1_0)
        ->and($v10->components)->not->toBeNull()
        ->and($document->validate($v10, $knownV10, $resolutionsV10)->isValid())->toBeTrue();

    // Validate workflow inputs against JSON Schema.
    expect($document->validateInputs($v10, 'adoptPet', ['petId' => 'pet-42'])->isValid())->toBeTrue()
        ->and($document->validateInputs($v10, 'adoptPet', [])->isValid())->toBeFalse()
        ->and($document->validateInputs($v10, 'adoptPet', ['petId' => 123])->isValid())->toBeFalse();

    // 2. Arazzo 1.1.0 JSON document with self URI and AsyncAPI channelPath.
    $v11Json = json_encode([
        'arazzo' => '1.1.0',
        '$self' => 'https://example.com/specs/events.arazzo.json',
        'info' => ['title' => 'Async Events 1.1', 'version' => '1.1.0'],
        'sourceDescriptions' => [
            ['name' => 'broker', 'url' => 'https://example.com/asyncapi.yaml', 'type' => 'asyncapi'],
        ],
        'workflows' => [
            [
                'workflowId' => 'publishAndWait',
                'steps' => [
                    [
                        'stepId' => 'emit',
                        'action' => 'send',
                        'channelPath' => '$sourceDescriptions.broker#/channels/orderCreated',
                        'successCriteria' => [['condition' => '$statusCode == 202']],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $v11 = $document->loadFromJson($v11Json);
    expect($v11->specVersion)->toBe(SpecVersion::V1_1)
        ->and($v11->self)->toBe('https://example.com/specs/events.arazzo.json')
        ->and($document->validate($v11)->isValid())->toBeTrue();

    // 3. Arazzo 1.2.0 multi-protocol document (OpenAPI + WSDL + AsyncAPI) loaded from a real file.
    $dir = sys_get_temp_dir().'/arazzo_doc_int_'.uniqid();
    mkdir($dir, 0777, true);
    $file = $dir.'/multi.arazzo.yaml';

    try {
        file_put_contents($file, <<<'YAML'
            arazzo: "1.2.0"
            info:
              title: Multi-Protocol 1.2
              version: "1.2.0"
            sourceDescriptions:
              - name: rest
                url: https://rest.example.com/openapi.yaml
                type: openapi
              - name: soap
                url: ./calc.wsdl
                type: wsdl
              - name: events
                url: ./events.asyncapi.yaml
                type: asyncapi
            workflows:
              - workflowId: multiProto
                steps:
                  - stepId: restStep
                    operationId: "$sourceDescriptions.rest.getSeed"
                  - stepId: soapStep
                    operationName: "$sourceDescriptions.soap.Add"
                  - stepId: asyncStep
                    action: send
                    channelPath: "$sourceDescriptions.events#/channels/audit"
            YAML);

        $v12 = $document->load($file);
        $knownAll = KnownOperations::none()
            ->withSource('rest', ['getSeed'])
            ->withSource('soap', ['Add'])
            ->withSource('events', ['audit']);
        $resolutionsAll = SourceResolutionCollection::fromArray([
            SourceResolution::valid('rest', 'https://rest.example.com/openapi.yaml', SourceType::Openapi),
            SourceResolution::valid('soap', './calc.wsdl', SourceType::Wsdl),
            SourceResolution::valid('events', './events.asyncapi.yaml', SourceType::Asyncapi),
        ]);

        expect($v12->specVersion)->toBe(SpecVersion::V1_2)
            ->and($v12->sourceDescriptions)->toHaveCount(3)
            ->and($document->validate($v12, $knownAll, $resolutionsAll)->isValid())->toBeTrue();

        // Cross-validation fails when a declared operation is absent from KnownOperations.
        $missingOpKnown = KnownOperations::none()
            ->withSource('rest', ['differentOp'])
            ->withSource('soap', ['Add']);

        $failedCross = $document->validate($v12, $missingOpKnown, $resolutionsAll);
        expect($failedCross->isValid())->toBeFalse()
            ->and(array_map(static fn ($e): string => $e->code, $failedCross->errors))
            ->toContain('step.operationid_resolves');

        // Extended Protobuf/RPC step parses cleanly and validates semantic rules when schema.invalid is disabled.
        $rpcDoc = $document->loadFromYaml(<<<'YAML'
            arazzo: "1.2.0"
            info:
              title: Extended RPC 1.2
              version: "1.2.0"
            sourceDescriptions:
              - name: rpc
                url: ./calc.proto
                type: protobuf
            workflows:
              - workflowId: rpcFlow
                steps:
                  - stepId: rpcStep
                    rpcMethod: "$sourceDescriptions.rpc.CalculatorService/Add"
                    rpcProtocol: twirp
            YAML);

        $semanticOnly = Document::make()->withValidatorPolicy(
            ValidatorPolicy::default()->withDisabled('schema.invalid'),
        );
        $knownRpc = KnownOperations::none()->withSource('rpc', ['CalculatorService/Add', '$sourceDescriptions.rpc.CalculatorService/Add']);
        $missingRpc = KnownOperations::none()->withSource('rpc', ['CalculatorService/Other']);

        expect($semanticOnly->validate($rpcDoc, $knownRpc)->isValid())->toBeTrue()
            ->and($semanticOnly->validate($rpcDoc, $missingRpc)->isValid())->toBeFalse();
    } finally {
        @unlink($file);
        @rmdir($dir);
    }
});

it('enforces ValidatorPolicy severity remapping, rule disabling, custom ValidationRuleInterface plugins, and DecodePolicy', function (): void {
    $docWithMissingGoto = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Policy Test
          version: "1.0.0"
        sourceDescriptions:
          - name: api
            url: https://api.example.com/openapi.yaml
            type: openapi
        workflows:
          - workflowId: wf
            steps:
              - stepId: step1
                operationId: "$sourceDescriptions.api.op1"
                onSuccess:
                  - name: jumpNowhere
                    type: goto
                    stepId: missingStep
        YAML);

    // Default strict validation rejects the unknown goto target.
    $defaultResult = Document::make()->validate($docWithMissingGoto);
    expect($defaultResult->isValid())->toBeFalse();
    $errorCode = $defaultResult->errors[0]->code;

    // Downgrading the rule to Warning yields a valid result with a warning.
    $downgradedDoc = Document::make()->withValidatorPolicy(
        ValidatorPolicy::default()->withSeverity($errorCode, Severity::Warning),
    );
    $downgradedResult = $downgradedDoc->validate($docWithMissingGoto);
    expect($downgradedResult->isValid())->toBeTrue()
        ->and(array_map(static fn ($w): string => $w->code, $downgradedResult->warnings))
        ->toContain($errorCode);

    // Disabling the rule eliminates both errors and warnings for that code.
    $disabledDoc = Document::make()->withValidatorPolicy(
        ValidatorPolicy::default()->withDisabled($errorCode),
    );
    $disabledResult = $disabledDoc->validate($docWithMissingGoto);
    expect($disabledResult->isValid())->toBeTrue()
        ->and(array_map(static fn ($w): string => $w->code, $disabledResult->warnings))
        ->not->toContain($errorCode);

    // Custom ValidationRuleInterface registered on one Document instance stays isolated from siblings.
    $customRule = new class() implements ValidationRuleInterface
    {
        public function code(): string
        {
            return 'custom.require_description';
        }

        public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
        {
            if ($doc->info->description === null || $doc->info->description === '') {
                $errors->error($this->code(), 'Document info.description is required by org policy.', '/info');
            }
        }
    };

    $validBase = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Minimal Valid
          version: "1.0.0"
        sourceDescriptions:
          - name: api
            url: https://api.example.com/openapi.yaml
            type: openapi
        workflows:
          - workflowId: wf
            steps:
              - stepId: s1
                operationId: "$sourceDescriptions.api.ping"
        YAML);

    $strictOrg = Document::make()->withRule($customRule);
    $orgResult = $strictOrg->validate($validBase);
    $plainResult = Document::make()->validate($validBase);

    expect($orgResult->isValid())->toBeFalse()
        ->and($orgResult->errors[0]->code)->toBe('custom.require_description')
        ->and($plainResult->isValid())->toBeTrue();

    // DecodePolicy rejects oversized payloads cleanly with LoaderException.
    $tinyPolicy = new DecodePolicy(maxBytes: 32);
    $tinyDoc = Document::make()->withDecodePolicy($tinyPolicy);
    expect(fn () => $tinyDoc->loadFromYaml(str_repeat("a: 1\n", 20)))
        ->toThrow(LoaderException::class);
});
