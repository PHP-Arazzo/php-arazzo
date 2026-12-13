<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Sources\Docs;

/**
 * Extracts every ```php fenced code block from a Markdown file in document order.
 *
 * @return list<string>
 */
function extractSourcesReadmePhpBlocks(string $markdownPath): array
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
function runSourcesReadmePhpProcess(array $command, ?string $cwd = null): array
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

function removeSourcesReadmeTempDir(string $dir): void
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
            removeSourcesReadmeTempDir($path);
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
function executeSourcesReadmeSnippet(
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

    return runSourcesReadmePhpProcess([PHP_BINARY, $scriptPath], $tmpDir);
}

it('lints every PHP code block in packages/sources/README.md cleanly under PHP 8.4', function (): void {
    $readmePath = dirname(__DIR__, 2).'/README.md';
    $licensePath = dirname(__DIR__, 2).'/LICENSE.md';

    expect(is_file($readmePath))->toBeTrue()
        ->and(is_file($licensePath))->toBeTrue();

    $blocks = extractSourcesReadmePhpBlocks($readmePath);
    expect($blocks)->toHaveCount(6);

    $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-sources-readme-lint-'.bin2hex(random_bytes(8));
    mkdir($tmpDir, 0777, true);

    try {
        foreach ($blocks as $index => $block) {
            $file = $tmpDir.DIRECTORY_SEPARATOR.'block_'.$index.'.php';
            file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n".$block."\n");

            $result = runSourcesReadmePhpProcess([PHP_BINARY, '-l', $file]);
            expect($result['exitCode'])->toBe(
                0,
                "PHP lint failed for sources README block #{$index}:\n{$result['stdout']}\n{$result['stderr']}",
            );
        }
    } finally {
        removeSourcesReadmeTempDir($tmpDir);
    }
});

it('executes every PHP code block in packages/sources/README.md verbatim against live classes', function (): void {
    $readmePath = dirname(__DIR__, 2).'/README.md';
    $blocks = extractSourcesReadmePhpBlocks($readmePath);
    expect($blocks)->toHaveCount(6);

    $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-sources-readme-exec-'.bin2hex(random_bytes(8));
    mkdir($tmpDir, 0777, true);

    $openApiJson = json_encode([
        'openapi' => '3.0.3',
        'info' => ['title' => 'Users API', 'version' => '1.0.0'],
        'paths' => [
            '/users/{id}' => [
                'get' => [
                    'operationId' => 'getUser',
                    'responses' => ['200' => ['description' => 'OK']],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $openApiPath = str_replace('\\', '/', $tmpDir.DIRECTORY_SEPARATOR.'openapi.json');

    $workflowYaml = <<<YAML
arazzo: '1.0.1'
info:
  title: Sources Readme Demo
  version: '1.0.0'
sourceDescriptions:
  - name: api
    url: '{$openApiPath}'
    type: openapi
workflows:
  - workflowId: fetchUser
    steps:
      - stepId: getUserStep
        operationId: getUser
YAML;

    file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'openapi.json', $openApiJson);
    file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'workflow.arazzo.yaml', $workflowYaml);

    try {
        // Block 0: Quickstart (withHttpClient, resolve, normalizeSources, 1-arg has/get, $op->normalized->path/method)
        $res0 = executeSourcesReadmeSnippet(
            $tmpDir,
            'block_0_quickstart',
            $blocks[0],
            prelude: <<<'PHP'
$sourceDescription = new \Alama\Arazzo\Contracts\Spec\SourceDescription(
    name: 'api',
    url: 'openapi.json',
    type: \Alama\Arazzo\Contracts\Spec\Enum\SourceType::Openapi,
);
$arazzoDocument = \Alama\Arazzo\Document\Document::make()->load('workflow.arazzo.yaml');
PHP,
        );
        expect($res0['exitCode'])->toBe(0, $res0['stderr'].$res0['stdout'])
            ->and($res0['stdout'])->toContain('Path: /users/{id}, Method: get');

        // Block 1: Extracting Known Operations for Validation
        $res1 = executeSourcesReadmeSnippet(
            $tmpDir,
            'block_1_known_operations',
            $blocks[1],
            epilogue: <<<'PHP'
if (!$knownOperations->has('api', 'getUser') || !$validation->isValid()) {
    fwrite(STDERR, json_encode($validation->toArray()));
    exit(1);
}
PHP,
        );
        expect($res1['exitCode'])->toBe(0, $res1['stderr'].$res1['stdout']);

        // Block 2: Registering Custom Fetchers (S3Fetcher implements SourceFetcherInterface with 2-arg fetch)
        $res2 = executeSourcesReadmeSnippet(
            $tmpDir,
            'block_2_custom_fetcher',
            $blocks[2],
            epilogue: <<<'PHP'
$fetcher = new S3Fetcher();
if (!$fetcher instanceof \Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface || $fetcher->fetch('s3://bucket/openapi.yaml', '') !== '') {
    fwrite(STDERR, 'S3Fetcher did not satisfy SourceFetcherInterface.');
    exit(1);
}
if (!$sources instanceof \Alama\Arazzo\Sources\Sources) {
    fwrite(STDERR, 'Sources::withFetcher did not return Sources.');
    exit(1);
}
PHP,
        );
        expect($res2['exitCode'])->toBe(0, $res2['stderr'].$res2['stdout']);

        // Block 3: Registering Custom Normalizers
        $res3 = executeSourcesReadmeSnippet(
            $tmpDir,
            'block_3_custom_normalizer',
            $blocks[3],
            prelude: <<<'PHP'
$customNormalizer = new class() implements \Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface
{
    public function sourceType(): \Alama\Arazzo\Contracts\Spec\Enum\SourceType
    {
        return \Alama\Arazzo\Contracts\Spec\Enum\SourceType::Graphql;
    }

    public function normalize(
        \Alama\Arazzo\Contracts\Spec\SourceDescription $source,
        string $rawContent,
        ?\Alama\Arazzo\Contracts\Spec\ArazzoDocument $document = null,
    ): array {
        return [];
    }
};
PHP,
            epilogue: <<<'PHP'
if (!$sources instanceof \Alama\Arazzo\Sources\Sources) {
    fwrite(STDERR, 'Sources::withNormalizer did not return Sources.');
    exit(1);
}
PHP,
        );
        expect($res3['exitCode'])->toBe(0, $res3['stderr'].$res3['stdout']);

        // Block 4: Seeding In-Memory Source Documents
        $res4 = executeSourcesReadmeSnippet(
            $tmpDir,
            'block_4_seeded_document',
            $blocks[4],
            prelude: <<<'PHP'
$openApiArray = [
    'openapi' => '3.0.3',
    'info' => ['title' => 'Example API', 'version' => '1.0.0'],
    'paths' => [],
];
PHP,
            epilogue: <<<'PHP'
$seeded = $sources->resolve(new \Alama\Arazzo\Contracts\Spec\SourceDescription('api', 'https://api.example/openapi.json', \Alama\Arazzo\Contracts\Spec\Enum\SourceType::Openapi));
if ($seeded->name !== 'api') {
    fwrite(STDERR, 'Seeded SourceDocument was not returned.');
    exit(1);
}
PHP,
        );
        expect($res4['exitCode'])->toBe(0, $res4['stderr'].$res4['stdout']);

        // Block 5: Dependency Injection & Enterprise Frameworks
        $res5 = executeSourcesReadmeSnippet(
            $tmpDir,
            'block_5_di',
            $blocks[5],
            prelude: <<<'PHP'
$app = new class()
{
    public function get(string $id): object
    {
        return match ($id) {
            \Psr\Http\Client\ClientInterface::class => new \GuzzleHttp\Client(),
            \Psr\Http\Message\RequestFactoryInterface::class => new \GuzzleHttp\Psr7\HttpFactory(),
            default => throw new \RuntimeException("Unexpected service {$id}"),
        };
    }
};
$container = new class($app)
{
    public mixed $resolved = null;

    /** @var array<string, string> */
    public array $aliases = [];

    public function __construct(private readonly object $app) {}

    public function singleton(string $abstract, callable $factory): void
    {
        $this->resolved = $factory($this->app);
        if (!$this->resolved instanceof $abstract) {
            throw new \RuntimeException("Factory did not return {$abstract}.");
        }
    }

    public function alias(string $abstract, string $alias): void
    {
        $this->aliases[$alias] = $abstract;
    }
};
PHP,
            epilogue: <<<'PHP'
if (
    !$container->resolved instanceof \Alama\Arazzo\Sources\SourcesInterface
    || !$container->resolved instanceof \Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface
    || ($container->aliases[\Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface::class] ?? null) !== \Alama\Arazzo\Sources\SourcesInterface::class
) {
    fwrite(STDERR, 'DI container registration failed.');
    exit(1);
}
PHP,
        );
        expect($res5['exitCode'])->toBe(0, $res5['stderr'].$res5['stdout']);
    } finally {
        removeSourcesReadmeTempDir($tmpDir);
    }
});
