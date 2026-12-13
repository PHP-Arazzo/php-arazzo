<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Document\Docs;

use Alama\Arazzo\Sources\Sources;

/**
 * Extracts every ```php fenced code block from a Markdown file in document order.
 *
 * @return list<string>
 */
function extractDocumentReadmePhpBlocks(string $markdownPath): array
{
    $markdown = (string) file_get_contents($markdownPath);
    preg_match_all('/```php\r?\n(.*?)\r?\n```/s', $markdown, $matches);

    return $matches[1];
}

/**
 * Runs a PHP CLI command using array argv (safe on both Windows and POSIX).
 *
 * @param  list<string>  $command
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function runDocumentReadmePhpProcess(array $command, ?string $cwd = null): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($command, $descriptors, $pipes, $cwd);
    expect($process)->not->toBeFalse();

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    return [
        'exitCode' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

function removeDocumentReadmeTempDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $entries = scandir($dir);
    if ($entries === false) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir.DIRECTORY_SEPARATOR.$entry;
        if (is_dir($path)) {
            removeDocumentReadmeTempDir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

/**
 * Executes an extracted README PHP snippet verbatim in an isolated PHP 8.4 subprocess
 * with strict types and all warnings/deprecations converted to ErrorException.
 *
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function executeDocumentReadmeSnippet(
    string $tmpDir,
    string $name,
    string $snippet,
    string $prelude = '',
    string $epilogue = '',
): array {
    $autoload = dirname(__DIR__, 4).'/vendor/autoload.php';
    $autoloadExport = var_export($autoload, true);

    $script = <<<PHP
<?php

declare(strict_types=1);

require {$autoloadExport};

error_reporting(E_ALL);
set_error_handler(static function (int \$severity, string \$message, string \$file, int \$line): never {
    throw new \\ErrorException(\$message, 0, \$severity, \$file, \$line);
});

{$prelude}

{$snippet}

{$epilogue}
PHP;

    $scriptPath = $tmpDir.DIRECTORY_SEPARATOR.$name.'.php';
    file_put_contents($scriptPath, $script);

    return runDocumentReadmePhpProcess([PHP_BINARY, $scriptPath], $tmpDir);
}

it('lints every PHP code block in packages/document/README.md cleanly under PHP 8.4', function (): void {
    $readmePath = dirname(__DIR__, 2).'/README.md';
    $licensePath = dirname(__DIR__, 2).'/LICENSE.md';

    expect(is_file($readmePath))->toBeTrue()
        ->and(is_file($licensePath))->toBeTrue();

    $blocks = extractDocumentReadmePhpBlocks($readmePath);
    expect($blocks)->toHaveCount(7);

    $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-doc-readme-lint-'.bin2hex(random_bytes(8));
    mkdir($tmpDir, 0777, true);

    try {
        foreach ($blocks as $index => $block) {
            $file = $tmpDir.DIRECTORY_SEPARATOR.'block_'.$index.'.php';
            file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n".$block."\n");

            $result = runDocumentReadmePhpProcess([PHP_BINARY, '-l', $file]);
            expect($result['exitCode'])->toBe(
                0,
                "PHP lint failed for document README block #{$index}:\n{$result['stdout']}\n{$result['stderr']}",
            );
        }
    } finally {
        removeDocumentReadmeTempDir($tmpDir);
    }
});

it('executes every PHP code block in packages/document/README.md verbatim against live classes', function (): void {
    $readmePath = dirname(__DIR__, 2).'/README.md';
    $blocks = extractDocumentReadmePhpBlocks($readmePath);
    expect($blocks)->toHaveCount(7);

    $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-doc-readme-exec-'.bin2hex(random_bytes(8));
    mkdir($tmpDir.DIRECTORY_SEPARATOR.'path'.DIRECTORY_SEPARATOR.'to', 0777, true);

    $openApiJson = json_encode([
        'openapi' => '3.0.3',
        'info' => ['title' => 'Example API', 'version' => '1.0.0'],
        'paths' => [
            '/orders' => [
                'post' => [
                    'operationId' => 'createOrder',
                    'responses' => ['200' => ['description' => 'OK']],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $openApiPath = str_replace('\\', '/', $tmpDir.DIRECTORY_SEPARATOR.'openapi.json');

    $validYaml = <<<YAML
arazzo: '1.0.1'
info:
  title: Readme Demo
  version: '1.0.0'
sourceDescriptions:
  - name: api
    url: '{$openApiPath}'
    type: openapi
workflows:
  - workflowId: loginAndOrder
    inputs:
      type: object
      required:
        - userId
      properties:
        userId:
          type: integer
        currency:
          type: string
          default: USD
    steps:
      - stepId: createOrderStep
        operationId: createOrder
YAML;

    // Invalid document (empty workflows) so Quickstart's !$validation->isValid() error loop executes $error->code.
    $invalidJson = json_encode([
        'arazzo' => '1.0.1',
        'info' => ['title' => 'Invalid Demo', 'version' => '1.0.0'],
        'sourceDescriptions' => [
            ['name' => 'api', 'url' => 'openapi.json', 'type' => 'openapi'],
        ],
        'workflows' => [],
    ], JSON_THROW_ON_ERROR);

    file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'openapi.json', $openApiJson);
    file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'workflow.arazzo.yaml', $validYaml);
    file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'path'.DIRECTORY_SEPARATOR.'to'.DIRECTORY_SEPARATOR.'workflow.arazzo.yaml', $validYaml);

    try {
        // Block 0: Quickstart (load, loadFromYaml, loadFromJson, validate, $error->code)
        $yamlExport = var_export($validYaml, true);
        $jsonExport = var_export($invalidJson, true);
        $res0 = executeDocumentReadmeSnippet(
            $tmpDir,
            'block_0_quickstart',
            $blocks[0],
            prelude: "\$yamlContent = {$yamlExport};\n\$jsonContent = {$jsonExport};",
        );
        expect($res0['exitCode'])->toBe(0, $res0['stderr'].$res0['stdout'])
            ->and($res0['stdout'])->toContain('[workflow.at_least_one]');

        // Block 1: Document Parsing & Loading
        $res1 = executeDocumentReadmeSnippet(
            $tmpDir,
            'block_1_loading',
            $blocks[1],
            prelude: '$documentFacade = \\Alama\\Arazzo\\Document\\Document::make();',
        );
        expect($res1['exitCode'])->toBe(0, $res1['stderr'].$res1['stdout'])
            ->and($res1['stdout'])->toContain('Title: Readme Demo')
            ->and($res1['stdout'])->toContain('Workflows count: 1');

        // Block 2: Semantic & Cross-Source Validation (runs whenever arazzo-sources is installed)
        if (class_exists(Sources::class)) {
            $res2 = executeDocumentReadmeSnippet(
                $tmpDir,
                'block_2_cross_source',
                $blocks[2],
                epilogue: <<<'PHP'
if (!$knownOperations->has('api', 'createOrder') || !$result->isValid()) {
    fwrite(STDERR, json_encode($result->toArray()));
    exit(1);
}
PHP,
            );
            expect($res2['exitCode'])->toBe(0, $res2['stderr'].$res2['stdout']);
        }

        // Block 3: Preflight Workflow Input Validation
        $res3 = executeDocumentReadmeSnippet(
            $tmpDir,
            'block_3_validate_inputs',
            $blocks[3],
            prelude: "\$documentFacade = \\Alama\\Arazzo\\Document\\Document::make();\n\$document = \$documentFacade->load('workflow.arazzo.yaml');",
            epilogue: <<<'PHP'
if (!$inputResult->isValid() || ($validatedInputs['userId'] ?? null) !== 42 || ($validatedInputs['currency'] ?? null) !== 'USD') {
    fwrite(STDERR, 'Unexpected validateInputs result: '.json_encode($validatedInputs));
    exit(1);
}
PHP,
        );
        expect($res3['exitCode'])->toBe(0, $res3['stderr'].$res3['stdout']);

        // Block 4: Customizing Decode Policies (maxBytes + YamlPolicy)
        $res4 = executeDocumentReadmeSnippet(
            $tmpDir,
            'block_4_decode_policy',
            $blocks[4],
            epilogue: <<<'PHP'
if ($policy->maxBytes !== 10 * 1024 * 1024 || $policy->yaml->maxAliases !== 50 || !$documentFacade instanceof \Alama\Arazzo\Document\Document) {
    fwrite(STDERR, 'Unexpected DecodePolicy configuration.');
    exit(1);
}
PHP,
        );
        expect($res4['exitCode'])->toBe(0, $res4['stderr'].$res4['stdout']);

        // Block 5: Registering Custom Validation Rules
        $res5 = executeDocumentReadmeSnippet(
            $tmpDir,
            'block_5_custom_rule',
            $blocks[5],
            prelude: <<<'PHP'
$customRule = new class() implements \Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface
{
    public function code(): string
    {
        return 'custom.readme_rule';
    }

    public function check(
        \Alama\Arazzo\Contracts\Spec\ArazzoDocument $doc,
        \Alama\Arazzo\Contracts\Validation\SymbolTable $symbols,
        \Alama\Arazzo\Contracts\Validation\ErrorCollector $errors,
    ): void {}
};
PHP,
            epilogue: <<<'PHP'
if (!$documentFacade instanceof \Alama\Arazzo\Document\Document || !\Alama\Arazzo\Document\Registries\ValidationRuleRegistry::make()->has('custom.readme_rule')) {
    fwrite(STDERR, 'Custom rule was not registered.');
    exit(1);
}
PHP,
        );
        expect($res5['exitCode'])->toBe(0, $res5['stderr'].$res5['stdout']);

        // Block 6: Dependency Injection & Enterprise Frameworks
        $res6 = executeDocumentReadmeSnippet(
            $tmpDir,
            'block_6_di',
            $blocks[6],
            prelude: <<<'PHP'
$container = new class()
{
    public mixed $resolved = null;

    public function singleton(string $abstract, callable $factory): void
    {
        $this->resolved = $factory();
        if (!$this->resolved instanceof $abstract) {
            throw new \RuntimeException("Factory did not return {$abstract}.");
        }
    }
};
PHP,
            epilogue: <<<'PHP'
if (!$container->resolved instanceof \Alama\Arazzo\Contracts\Interfaces\DocumentInterface) {
    fwrite(STDERR, 'DI container did not resolve DocumentInterface.');
    exit(1);
}
PHP,
        );
        expect($res6['exitCode'])->toBe(0, $res6['stderr'].$res6['stdout']);
    } finally {
        removeDocumentReadmeTempDir($tmpDir);
    }
});
