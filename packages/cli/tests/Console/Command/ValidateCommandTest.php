<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Tests\Console\Command;

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Console\Command\ValidateCommand;
use Alama\Arazzo\Sources\SourcesInterface;
use Mockery;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function createDocWithExtensions(string $dir): string
{
    $path = $dir.'/extensions.arazzo.yaml';
    $content = <<<'YAML'
arazzo: "1.1.0"
info:
  title: Extensions Repro
  version: "1.0"
sourceDescriptions:
  - name: api
    url: http://localhost:8002/docs/api.json
    type: openapi
workflows:
  - workflowId: testWf
    steps:
      - stepId: step1
        operationId: api.doSomething
        parameters:
          - name: payload
            in: x-body
            value: data
        onSuccess:
          - name: invokeSub
            type: x-invoke
            workflowId: testWf
YAML;
    file_put_contents($path, $content);

    return $path;
}

function createDocWithDuplicateReplacements(string $dir): string
{
    $path = $dir.'/duplicate-replacements.arazzo.yaml';
    $content = <<<'YAML'
arazzo: "1.0.0"
info:
  title: Duplicate Replacements Repro
  version: "1.0"
sourceDescriptions:
  - name: api
    url: http://localhost:8002/docs/api.json
    type: openapi
workflows:
  - workflowId: testWf
    steps:
      - stepId: step1
        operationId: api.doSomething
        requestBody:
          contentType: application/json
          replacements:
            - target: /prop
              value: "first"
            - target: /prop
              value: "second"
YAML;
    file_put_contents($path, $content);

    return $path;
}

function createDocWithUnknownField(string $dir): string
{
    $path = $dir.'/unknown-field.arazzo.yaml';
    $content = <<<'YAML'
arazzo: "1.0.0"
info:
  title: Unknown Field Repro
  version: "1.0"
unknownField: "surprise"
sourceDescriptions:
  - name: api
    url: http://localhost:8002/docs/api.json
    type: openapi
workflows:
  - workflowId: testWf
    steps:
      - stepId: step1
        operationId: api.doSomething
YAML;
    file_put_contents($path, $content);

    return $path;
}

it('fails on duplicate replacements by default with exit code 1', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithDuplicateReplacements($tempDir);

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute(['file' => $file]);

        expect($status)->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('step.request_body_replacements_duplicate_target');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('demotes severity via --policy validation.severity CLI flag and exits 0 when only warnings remain', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithDuplicateReplacements($tempDir);

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
            '--policy' => ['validation.severity.step.request_body_replacements_duplicate_target=warn'],
        ]);

        expect($status)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid')
            ->and($tester->getDisplay())->toContain('Warnings:')
            ->and($tester->getDisplay())->toContain('step.request_body_replacements_duplicate_target');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('disables rule via --policy validation.disabled CLI flag', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithDuplicateReplacements($tempDir);

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
            '--policy' => ['validation.disabled=step.request_body_replacements_duplicate_target'],
        ]);

        expect($status)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid')
            ->and($tester->getDisplay())->not->toContain('step.request_body_replacements_duplicate_target');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('toggles strict mode via --policy validation.strict=false', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithUnknownField($tempDir);

    try {
        // By default strict is true -> doc.unknown_field is an Error -> FAILURE
        $strictTester = new CommandTester(new ValidateCommand());
        $strictStatus = $strictTester->execute(['file' => $file]);
        expect($strictStatus)->toBe(Command::FAILURE)
            ->and($strictTester->getDisplay())->toContain('doc.unknown_field');

        // With --policy validation.strict=false -> doc.unknown_field is a Warning -> SUCCESS
        $nonStrictTester = new CommandTester(new ValidateCommand());
        $nonStrictStatus = $nonStrictTester->execute([
            'file' => $file,
            '--policy' => ['validation.strict=false'],
        ]);
        expect($nonStrictStatus)->toBe(Command::SUCCESS)
            ->and($nonStrictTester->getDisplay())->toContain('✔ valid')
            ->and($nonStrictTester->getDisplay())->toContain('doc.unknown_field');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('loads policy from config file and allows --policy CLI flags to override', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithDuplicateReplacements($tempDir);
    $configFile = $tempDir.'/custom-validate.json';

    // Config disables the rule
    file_put_contents($configFile, json_encode([
        'validator' => [
            'disabled' => ['step.request_body_replacements_duplicate_target'],
        ],
    ]));

    try {
        // 1. With config file alone, rule is disabled -> SUCCESS
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
            '--config' => $configFile,
        ]);
        expect($status)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->not->toContain('step.request_body_replacements_duplicate_target');

        // 2. Overriding config with --policy validation.enabled re-enables the rule -> FAILURE
        $overrideTester = new CommandTester(new ValidateCommand());
        $overrideStatus = $overrideTester->execute([
            'file' => $file,
            '--config' => $configFile,
            '--policy' => ['validation.enabled=step.request_body_replacements_duplicate_target'],
        ]);
        expect($overrideStatus)->toBe(Command::FAILURE)
            ->and($overrideTester->getDisplay())->toContain('step.request_body_replacements_duplicate_target');
    } finally {
        unlink($configFile);
        unlink($file);
        rmdir($tempDir);
    }
});

it('rejects invalid validation.severity format with exit code 2 (Command::INVALID)', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithDuplicateReplacements($tempDir);

    try {
        $tester = new CommandTester(new ValidateCommand());

        // Missing rule code
        $statusMissing = $tester->execute([
            'file' => $file,
            '--policy' => ['validation.severity.=warn'],
        ]);
        expect($statusMissing)->toBe(Command::INVALID)
            ->and($tester->getDisplay())->toContain('Unknown policy path');

        // Invalid level
        $statusBogus = $tester->execute([
            'file' => $file,
            '--policy' => ['validation.severity.some-rule=bogus'],
        ]);
        expect($statusBogus)->toBe(Command::INVALID)
            ->and($tester->getDisplay())->toContain("Invalid value for 'validation.severity.some-rule'");
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('passes documents with beyond-spec extensions in default permissive mode but rejects them with validation.conformance=true', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_conf_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithExtensions($tempDir);

    try {
        // 1. Default (permissive) -> SUCCESS
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute(['file' => $file]);
        expect($status)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid');

        // 2. Conformance mode -> FAILURE
        $confTester = new CommandTester(new ValidateCommand());
        $confStatus = $confTester->execute([
            'file' => $file,
            '--policy' => ['validation.conformance=true'],
        ]);
        expect($confStatus)->toBe(Command::FAILURE)
            ->and($confTester->getDisplay())->toContain('✘ invalid')
            ->and($confTester->getDisplay())->toContain('step.parameter_in_valid')
            ->and($confTester->getDisplay())->toContain('action.type_valid');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

function createDocWithSourcesTest(string $dir, string $sourceUrl, ?string $sourceType = 'openapi'): string
{
    $typeLine = $sourceType !== null ? "    type: {$sourceType}" : '';
    $path = $dir.'/doc.arazzo.yaml';
    $content = <<<YAML
arazzo: "1.0.0"
info:
  title: Source Resolution Test
  version: "1.0"
sourceDescriptions:
  - name: api
    url: {$sourceUrl}
{$typeLine}
workflows:
  - workflowId: testWf
    steps:
      - stepId: step1
        operationId: api.doSomething
YAML;
    file_put_contents($path, $content);

    return $path;
}

it('fetches and validates every source in resolve mode when --resolve-sources is supplied', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_resolve_'.uniqid();
    mkdir($tempDir);
    $openapiFile = $tempDir.'/openapi.yaml';
    file_put_contents($openapiFile, "openapi: 3.0.0\ninfo:\n  title: Petstore\n  version: 1.0.0\npaths:\n  /pets:\n    get:\n      operationId: doSomething\n");
    $file = createDocWithSourcesTest($tempDir, './openapi.yaml', 'openapi');

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
            '--resolve-sources' => true,
        ]);

        expect($status)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid')
            ->and($tester->getDisplay())->not->toContain('source.');
    } finally {
        unlink($openapiFile);
        unlink($file);
        rmdir($tempDir);
    }
});

it('reports unreadable source with source.unreadable in resolve mode', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_resolve_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithSourcesTest($tempDir, './missing.yaml', 'openapi');

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
            '--resolve-sources' => true,
        ]);

        expect($status)->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('✘ invalid')
            ->and($tester->getDisplay())->toContain('source.unreadable')
            ->and($tester->getDisplay())->toContain('/sourceDescriptions/0/url');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('reports unparseable source with source.unparseable in resolve mode', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_resolve_'.uniqid();
    mkdir($tempDir);
    $badFile = $tempDir.'/bad.yaml';
    file_put_contents($badFile, "invalid: [unclosed yaml\n");
    $file = createDocWithSourcesTest($tempDir, './bad.yaml', 'openapi');

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
            '--resolve-sources' => true,
        ]);

        expect($status)->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('✘ invalid')
            ->and($tester->getDisplay())->toContain('source.unparseable')
            ->and($tester->getDisplay())->toContain('/sourceDescriptions/0/url');
    } finally {
        unlink($badFile);
        unlink($file);
        rmdir($tempDir);
    }
});

it('reports declared type mismatch with source.type_matches in resolve mode', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_resolve_'.uniqid();
    mkdir($tempDir);
    $openapiFile = $tempDir.'/openapi.yaml';
    file_put_contents($openapiFile, "openapi: 3.0.0\ninfo:\n  title: Petstore\n  version: 1.0.0\npaths:\n  /pets:\n    get:\n      operationId: doSomething\n");
    // Points to openapi.yaml, but declared type is arazzo
    $file = createDocWithSourcesTest($tempDir, './openapi.yaml', 'arazzo');

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
            '--resolve-sources' => true,
        ]);

        expect($status)->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('✘ invalid')
            ->and($tester->getDisplay())->toContain('source.type_matches')
            ->and($tester->getDisplay())->toContain('/sourceDescriptions/0/type');
    } finally {
        unlink($openapiFile);
        unlink($file);
        rmdir($tempDir);
    }
});

it('stays offline without --resolve-sources even when source file is missing', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_offline_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithSourcesTest($tempDir, './missing.yaml', 'openapi');

    try {
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute([
            'file' => $file,
        ]);

        expect($status)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid')
            ->and($tester->getDisplay())->not->toContain('source.unreadable');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('validates WSDL and Protobuf sources end-to-end when --resolve-sources is supplied', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_protocols_'.uniqid();
    mkdir($tempDir);

    $wsdlPath = $tempDir.'/calculator.wsdl';
    copy(__DIR__.'/../../../../protocol-soap/tests/fixtures/calculator.wsdl', $wsdlPath);

    $protoPath = $tempDir.'/calculator.proto';
    copy(__DIR__.'/../../../../protocol-rpc/tests/Fixtures/calculator.proto', $protoPath);

    $badProtoPath = $tempDir.'/bad.proto';
    file_put_contents($badProtoPath, '<<<not valid proto3>>>');

    $validWsdlDoc = $tempDir.'/valid-soap.arazzo.yaml';
    file_put_contents($validWsdlDoc, <<<'YAML'
arazzo: "1.2.0"
info:
  title: Valid SOAP
  version: "1.0"
sourceDescriptions:
  - name: calc
    url: ./calculator.wsdl
    type: wsdl
workflows:
  - workflowId: addWf
    steps:
      - stepId: add
        operationName: "$sourceDescriptions.calc.Add"
YAML);

    $unknownWsdlOpDoc = $tempDir.'/bad-op-soap.arazzo.yaml';
    file_put_contents($unknownWsdlOpDoc, <<<'YAML'
arazzo: "1.2.0"
info:
  title: Unknown SOAP Op
  version: "1.0"
sourceDescriptions:
  - name: calc
    url: ./calculator.wsdl
    type: wsdl
workflows:
  - workflowId: addWf
    steps:
      - stepId: add
        operationName: "$sourceDescriptions.calc.NonExistentOperation"
YAML);

    $validProtoDoc = $tempDir.'/valid-proto.arazzo.yaml';
    file_put_contents($validProtoDoc, <<<'YAML'
arazzo: "1.2.0"
info:
  title: Valid Proto
  version: "1.0"
sourceDescriptions:
  - name: calc
    url: ./calculator.proto
    type: protobuf
workflows:
  - workflowId: rpcWf
    steps:
      - stepId: callRpc
        rpcMethod: "$sourceDescriptions.calc.CalculatorService/Add"
        rpcProtocol: twirp
YAML);

    $unknownProtoOpDoc = $tempDir.'/bad-op-proto.arazzo.yaml';
    file_put_contents($unknownProtoOpDoc, <<<'YAML'
arazzo: "1.2.0"
info:
  title: Unknown Proto Op
  version: "1.0"
sourceDescriptions:
  - name: calc
    url: ./calculator.proto
    type: protobuf
workflows:
  - workflowId: rpcWf
    steps:
      - stepId: callRpc
        rpcMethod: "$sourceDescriptions.calc.CalculatorService/NonExistent"
        rpcProtocol: twirp
YAML);

    $badProtoDoc = $tempDir.'/bad-proto.arazzo.yaml';
    file_put_contents($badProtoDoc, <<<'YAML'
arazzo: "1.2.0"
info:
  title: Bad Proto
  version: "1.0"
sourceDescriptions:
  - name: calc
    url: ./bad.proto
    type: protobuf
workflows:
  - workflowId: rpcWf
    steps:
      - stepId: callRpc
        rpcMethod: "$sourceDescriptions.calc.CalculatorService/Add"
        rpcProtocol: twirp
YAML);

    try {
        $tester = new CommandTester(new ValidateCommand());

        expect($tester->execute(['file' => $validWsdlDoc, '--resolve-sources' => true]))->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid');

        expect($tester->execute(['file' => $unknownWsdlOpDoc, '--resolve-sources' => true]))->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('step.wsdl_step');

        expect($tester->execute(['file' => $validProtoDoc, '--resolve-sources' => true, '--policy' => ['validation.disabled=schema.invalid']]))->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid');

        expect($tester->execute(['file' => $unknownProtoOpDoc, '--resolve-sources' => true, '--policy' => ['validation.disabled=schema.invalid']]))->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('step.rpc_step');

        expect($tester->execute(['file' => $badProtoDoc, '--resolve-sources' => true, '--policy' => ['validation.disabled=schema.invalid']]))->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('source.unparseable');
    } finally {
        array_map('unlink', glob($tempDir.'/*') ?: []);
        @rmdir($tempDir);
    }
});

it('fails instead of swallowing errors when resolve sources throws', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_throw_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithSourcesTest($tempDir, './openapi.yaml', 'openapi');

    $sources = Mockery::mock(SourcesInterface::class);
    $sources->shouldReceive('withNormalizer')->andReturnSelf();
    $sources->shouldReceive('withPolicy')->andReturnSelf();
    $sources->shouldReceive('inspectSources')
        ->once()
        ->andThrow(new RuntimeException('Source resolver boom'));
    $sources->shouldReceive('knownOperations')
        ->once()
        ->andThrow(new RuntimeException('Offline resolver boom'));

    try {
        $tester = new CommandTester(new ValidateCommand(
            arazzo: Arazzo::make()->withSources($sources),
        ));

        $resolveStatus = $tester->execute([
            'file' => $file,
            '--resolve-sources' => true,
        ]);

        expect($resolveStatus)->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('SOURCE RESOLUTION ERROR')
            ->and($tester->getDisplay())->toContain('Source resolver boom')
            ->and($tester->getDisplay())->not->toContain('✔ valid');

        // Without --resolve-sources, offline fallback still degrades gracefully
        $offlineStatus = $tester->execute([
            'file' => $file,
        ]);

        expect($offlineStatus)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid');
    } finally {
        unlink($file);
        rmdir($tempDir);
    }
});

it('does not auto execute php config from document directory', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_rce_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithSourcesTest($tempDir, './openapi.yaml', 'openapi');
    $markerFile = $tempDir.'/rce-marker.txt';
    $phpConfig = $tempDir.'/arazzo.validate.php';

    file_put_contents(
        $phpConfig,
        sprintf(
            "<?php file_put_contents(%s, 'executed'); return [];",
            var_export($markerFile, true),
        ),
    );

    $previousCwd = getcwd() ?: '.';

    try {
        // 1. Document in an untrusted directory outside caller CWD
        $tester = new CommandTester(new ValidateCommand());
        $status = $tester->execute(['file' => $file]);

        expect($status)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid')
            ->and(file_exists($markerFile))->toBeFalse();

        // 2. Even when caller CWD is the untrusted directory itself
        chdir($tempDir);
        $cwdTester = new CommandTester(new ValidateCommand());
        $cwdStatus = $cwdTester->execute(['file' => basename($file)]);

        expect($cwdStatus)->toBe(Command::SUCCESS)
            ->and($cwdTester->getDisplay())->toContain('✔ valid')
            ->and(file_exists($markerFile))->toBeFalse();
    } finally {
        chdir($previousCwd);
        if (file_exists($markerFile)) {
            unlink($markerFile);
        }
        unlink($phpConfig);
        unlink($file);
        rmdir($tempDir);
    }
});

it('loads config when explicitly passed via option', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_val_explicit_php_'.uniqid();
    mkdir($tempDir);
    $file = createDocWithDuplicateReplacements($tempDir);
    $phpConfig = $tempDir.'/arazzo.validate.php';

    file_put_contents(
        $phpConfig,
        "<?php return Alama\Arazzo\Contracts\Validation\ValidatorPolicy::default()"
        ."->withSeverity('step.request_body_replacements_duplicate_target', Alama\Arazzo\Contracts\Validation\Severity::Warning);",
    );

    try {
        // Without --config, duplicate replacements error fails validation (PHP config in target dir is ignored)
        $withoutConfigTester = new CommandTester(new ValidateCommand());
        $withoutConfigStatus = $withoutConfigTester->execute(['file' => $file]);

        expect($withoutConfigStatus)->toBe(Command::FAILURE)
            ->and($withoutConfigTester->getDisplay())->toContain('step.request_body_replacements_duplicate_target');

        // With explicit --config=<path>, PHP ValidatorPolicy overrides are applied and validation exits 0
        $withConfigTester = new CommandTester(new ValidateCommand());
        $withConfigStatus = $withConfigTester->execute([
            'file' => $file,
            '--config' => $phpConfig,
        ]);

        expect($withConfigStatus)->toBe(Command::SUCCESS)
            ->and($withConfigTester->getDisplay())->toContain('✔ valid')
            ->and($withConfigTester->getDisplay())->toContain('Warnings:')
            ->and($withConfigTester->getDisplay())->toContain('step.request_body_replacements_duplicate_target');
    } finally {
        unlink($phpConfig);
        unlink($file);
        rmdir($tempDir);
    }
});
