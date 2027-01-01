<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Documentation consistency contract (#474)
|--------------------------------------------------------------------------
| Asserts that developer documentation and agent steering files stay aligned
| with quality gate requirements: explicit PHPMD design metrics in
| CODING-STANDARDS.md, and Windows PHP 8.4 setup and reactive wakeup
| patterns in AGENTS.md.
*/

function codingStandardsContents(string $repo): string
{
    $path = $repo.'/docs/CODING-STANDARDS.md';

    expect(file_exists($path))->toBeTrue('docs/CODING-STANDARDS.md must exist');

    return (string) file_get_contents($path);
}

function agentsDocContents(string $repo): string
{
    $path = $repo.'/AGENTS.md';

    expect(file_exists($path))->toBeTrue('AGENTS.md must exist at repository root');

    return (string) file_get_contents($path);
}

function gitattributesContents(string $repo): string
{
    $path = $repo.'/.gitattributes';

    expect(file_exists($path))->toBeTrue('.gitattributes must exist at repository root');

    return (string) file_get_contents($path);
}

function coverageInsightsDocContents(string $repo): string
{
    $path = $repo.'/.agents/skills/coverage-insights/SKILL.md';

    expect(file_exists($path))->toBeTrue('.agents/skills/coverage-insights/SKILL.md must exist');

    return (string) file_get_contents($path);
}

it('test_coding_standards_metrics_documented', function () {
    $repo = dirname(__DIR__, 2);
    $contents = codingStandardsContents($repo);

    expect($contents)
        ->toContain('CouplingBetweenObjects')
        ->toContain('13')
        ->toContain('ExcessiveClassComplexity')
        ->toContain('50')
        ->toContain('NPathComplexity')
        ->toContain('200')
        ->toContain('LongVariable')
        ->toContain('20')
        ->toContain('Single-Concern')
        ->toContain('@internal');
});

it('test_coding_standards_named_arguments_documented', function () {
    $repo = dirname(__DIR__, 2);
    $contents = codingStandardsContents($repo);

    expect($contents)
        ->toContain('named arguments')
        ->toContain('NormalizedOpenApiOperation');
});

it('test_agents_doc_windows_guidance', function () {
    $repo = dirname(__DIR__, 2);
    $contents = agentsDocContents($repo);

    expect($contents)
        ->toContain('8.4')
        ->toContain('Windows')
        ->toContain('PATH')
        ->toContain('docs/WINDOWS.md')
        ->toContain('reactive');

    $windowsDoc = $repo.'/docs/WINDOWS.md';
    expect(file_exists($windowsDoc))->toBeTrue('docs/WINDOWS.md must exist');
    expect((string) file_get_contents($windowsDoc))
        ->toContain('8.4')
        ->toContain('bootstrap-worktree.ps1')
        ->toContain('GH_PAGER');
});

it('test_gitattributes_lf_rules', function () {
    $repo = dirname(__DIR__, 2);
    $contents = gitattributesContents($repo);

    expect($contents)
        ->toContain('* text=auto eol=lf');
});

it('test_coverage_insights_driver_notes', function () {
    $repo = dirname(__DIR__, 2);
    $contents = coverageInsightsDocContents($repo);

    expect($contents)
        ->toContain('Xdebug')
        ->toContain('PCOV')
        ->toContain('ArchTest')
        ->toContain('PHPUnit 11');
});

it('test_issue_tracker_agent_doc_exists', function () {
    $repo = dirname(__DIR__, 2);
    $path = $repo.'/docs/agents/issue-tracker.md';

    expect(file_exists($path))->toBeTrue('docs/agents/issue-tracker.md must exist');

    $contents = (string) file_get_contents($path);
    expect($contents)
        ->toContain('gh issue view')
        ->toContain('PHP-Arazzo/php-arazzo')
        ->toContain('Closes #<number>');
});

it('test_coding_standards_context_dto_and_test_doubles_documented', function () {
    $repo = dirname(__DIR__, 2);
    $contents = codingStandardsContents($repo);

    expect($contents)
        ->toContain('EvaluationContext')
        ->toContain('TestExpression')
        ->toContain('Expression\\Criteria\\Enum')
        ->not->toContain('ExpressionEngine')
        ->not->toContain('Evaluation\\Enum');
});

it('test_windows_bootstrap_hooks_and_fast_first_guidance', function () {
    $repo = dirname(__DIR__, 2);

    $windows = (string) file_get_contents($repo.'/docs/WINDOWS.md');
    expect($windows)
        ->toContain('git grep -n -e')
        ->toContain('Single-quote');

    $bootstrap = (string) file_get_contents($repo.'/scripts/bootstrap-worktree.ps1');
    expect($bootstrap)->toContain('core.hooksPath .githooks');

    $agents = agentsDocContents($repo);
    expect($agents)
        ->toContain('Fast-First Feedback Loops')
        ->toContain('composer run phpmd')
        ->toContain('phpmd-<pkg>')
        ->toContain('docs/WINDOWS.md');

    $claude = (string) file_get_contents($repo.'/CLAUDE.md');
    expect($claude)->toContain('AGENTS.md');
});

it('it_keeps_document_and_sources_readme_snippets_executable', function () {
    $repo = dirname(__DIR__, 2);

    $documentReadme = (string) file_get_contents($repo.'/packages/document/README.md');
    $sourcesReadme = (string) file_get_contents($repo.'/packages/sources/README.md');

    expect(is_file($repo.'/packages/document/LICENSE.md'))->toBeTrue()
        ->and(is_file($repo.'/packages/sources/LICENSE.md'))->toBeTrue();

    expect($documentReadme)
        ->toContain('loadFromYaml(')
        ->toContain('loadFromJson(')
        ->toContain('$error->code')
        ->toContain('maxBytes:')
        ->toContain('YamlPolicy(')
        ->not->toContain('->parse(')
        ->not->toContain('$error->rule')
        ->not->toContain('maxFileSize:')
        ->not->toContain('maxYamlAliases:');

    expect($sourcesReadme)
        ->toContain("\$operations->has('\$sourceDescriptions.api.getUser')")
        ->toContain("\$operations->get('\$sourceDescriptions.api.getUser')")
        ->toContain('$op->normalized->path')
        ->toContain('$op->normalized->method')
        ->toContain('public function fetch(string $urlOrPath, string $basePath): string')
        ->not->toContain("has('api', 'getUser')")
        ->not->toContain("get('api', 'getUser')")
        ->not->toContain('$op->path')
        ->not->toContain('$op->method')
        ->not->toContain('public function fetch(string $url): string');

    $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-docs-consistency-'.bin2hex(random_bytes(8));
    mkdir($tmpDir, 0777, true);

    try {
        foreach (['document' => $documentReadme, 'sources' => $sourcesReadme] as $pkg => $markdown) {
            preg_match_all('/```php\r?\n(.*?)\r?\n```/s', $markdown, $matches);
            expect($matches[1])->not->toBeEmpty("Expected PHP code snippets in packages/{$pkg}/README.md");

            foreach ($matches[1] as $index => $snippet) {
                $file = $tmpDir.DIRECTORY_SEPARATOR."{$pkg}_{$index}.php";
                file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n".$snippet."\n");

                $process = proc_open(
                    [PHP_BINARY, '-l', $file],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                expect($process)->not->toBeFalse();
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);

                expect(proc_close($process))->toBe(
                    0,
                    "PHP lint failed for packages/{$pkg}/README.md snippet #{$index}:\n{$stdout}\n{$stderr}",
                );
            }
        }
    } finally {
        foreach (glob($tmpDir.DIRECTORY_SEPARATOR.'*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tmpDir);
    }
});

/**
 * Resolve a short class name against a PHP snippet's `use` import map.
 *
 * @param  array<string, string>  $imports
 */
function resolveSnippetSymbol(string $name, array $imports): string
{
    $trimmed = ltrim($name, '\\');

    if (str_contains($trimmed, '\\')) {
        return $trimmed;
    }

    return $imports[$trimmed] ?? $trimmed;
}

/**
 * Verify a reflected class/interface/enum is public (not tagged `@internal`).
 */
function assertPublicApiClass(string $fqcn, string $context): ReflectionClass
{
    $exists = class_exists($fqcn) || interface_exists($fqcn) || enum_exists($fqcn);
    expect($exists)->toBeTrue("Referenced symbol {$fqcn} does not exist ({$context})");

    /** @var class-string $fqcn */
    $reflection = new ReflectionClass($fqcn);
    $docComment = (string) $reflection->getDocComment();

    expect(preg_match('/@internal\b/', $docComment) === 1)->toBeFalse(
        "README snippet must not reference @internal class {$fqcn} ({$context})",
    );

    return $reflection;
}

/**
 * Walk a balanced parenthesis group starting at `$offset` (pointing to `(`) and return the index after `)`.
 */
function skipBalancedParens(string $code, int $offset): ?int
{
    $length = strlen($code);
    if ($offset >= $length || $code[$offset] !== '(') {
        return null;
    }

    $depth = 0;
    $inSingle = false;
    $inDouble = false;

    for ($i = $offset; $i < $length; $i++) {
        $ch = $code[$i];

        if ($inSingle) {
            if ($ch === '\\') {
                $i++;
            } elseif ($ch === "'") {
                $inSingle = false;
            }

            continue;
        }

        if ($inDouble) {
            if ($ch === '\\') {
                $i++;
            } elseif ($ch === '"') {
                $inDouble = false;
            }

            continue;
        }

        if ($ch === "'") {
            $inSingle = true;
        } elseif ($ch === '"') {
            $inDouble = true;
        } elseif ($ch === '(') {
            $depth++;
        } elseif ($ch === ')') {
            $depth--;
            if ($depth === 0) {
                return $i + 1;
            }
        }
    }

    return null;
}

/**
 * Extract only the top-level chained `->method(...)` names immediately following `$offset` in `$code`.
 *
 * @return list<string>
 */
function extractTopLevelMethodChain(string $code, int $offset): array
{
    $methods = [];
    $length = strlen($code);
    $cursor = $offset;

    while ($cursor < $length) {
        if (preg_match('/\G\s*->([A-Za-z_]\w*)\s*\(/', $code, $match, PREG_OFFSET_CAPTURE, $cursor) !== 1) {
            break;
        }

        $methods[] = $match[1][0];
        $openParenPos = $match[0][1] + strlen($match[0][0]) - 1;
        $afterClose = skipBalancedParens($code, $openParenPos);
        if ($afterClose === null) {
            break;
        }

        $cursor = $afterClose;
    }

    return $methods;
}

/**
 * Resolve the static method return class/interface name from Reflection or `@method static` docblocks.
 */
function verifyStaticMethodCall(ReflectionClass $class, string $method, string $context): ?string
{
    if ($class->hasMethod($method)) {
        $refMethod = $class->getMethod($method);
        expect($refMethod->isPublic())->toBeTrue("{$class->getName()}::{$method}() must be public ({$context})")
            ->and($refMethod->isStatic())->toBeTrue("{$class->getName()}::{$method}() must be static ({$context})")
            ->and(preg_match('/@internal\b/', (string) $refMethod->getDocComment()) === 1)->toBeFalse(
                "{$class->getName()}::{$method}() must not be @internal ({$context})",
            );

        $returnType = $refMethod->getReturnType();
        if ($returnType instanceof ReflectionNamedType && !$returnType->isBuiltin()) {
            $typeName = $returnType->getName();

            return match ($typeName) {
                'self', 'static' => $class->getName(),
                default => $typeName,
            };
        }

        return null;
    }

    // Facade static proxies such as Alama\Arazzo\Arazzo expose `@method static ReturnType method(...)`
    $docComment = (string) $class->getDocComment();
    $pattern = '/@method\s+static\s+([^\s]+)\s+'.preg_quote($method, '/').'\s*\(/';
    $matched = preg_match($pattern, $docComment, $match) === 1;

    expect($class->hasMethod('__callStatic') && $matched)->toBeTrue(
        "Static method {$class->getName()}::{$method}() does not exist ({$context})",
    );

    $returnShort = ltrim($match[1], '?\\');
    $sourceFile = $class->getFileName();
    if ($sourceFile === false) {
        return null;
    }

    $source = (string) file_get_contents($sourceFile);
    $fileImports = [];
    if (preg_match_all('/^use\s+([^;\s]+)(?:\s+as\s+([A-Za-z_]\w*))?;/m', $source, $useMatches, PREG_SET_ORDER) > 0) {
        foreach ($useMatches as $useMatch) {
            $fqcn = ltrim($useMatch[1], '\\');
            $alias = $useMatch[2] ?? basename(str_replace('\\', '/', $fqcn));
            $fileImports[$alias] = $fqcn;
        }
    }

    $resolved = $fileImports[$returnShort] ?? ($class->getNamespaceName().'\\'.$returnShort);

    return (class_exists($resolved) || interface_exists($resolved) || enum_exists($resolved)) ? $resolved : null;
}

/**
 * Verify an instance method call exists, is public, and is not `@internal`, returning its return type if known.
 */
function verifyInstanceMethodCall(string $receiverFqcn, string $method, string $context): ?string
{
    $refClass = assertPublicApiClass($receiverFqcn, $context);
    expect($refClass->hasMethod($method))->toBeTrue(
        "Method {$receiverFqcn}::{$method}() does not exist ({$context})",
    );

    $refMethod = $refClass->getMethod($method);
    expect($refMethod->isPublic())->toBeTrue("{$receiverFqcn}::{$method}() must be public ({$context})")
        ->and(preg_match('/@internal\b/', (string) $refMethod->getDocComment()) === 1)->toBeFalse(
            "{$receiverFqcn}::{$method}() must not be @internal ({$context})",
        );

    $returnType = $refMethod->getReturnType();
    if ($returnType instanceof ReflectionNamedType && !$returnType->isBuiltin()) {
        $typeName = $returnType->getName();

        return match ($typeName) {
            'self', 'static' => $receiverFqcn,
            default => $typeName,
        };
    }

    return null;
}

it('it_keeps_root_and_core_readme_snippets_valid', function () {
    $repo = dirname(__DIR__, 2);

    $rootReadme = (string) file_get_contents($repo.'/README.md');
    $coreReadme = (string) file_get_contents($repo.'/packages/core/README.md');

    foreach (['README.md' => $rootReadme, 'packages/core/README.md' => $coreReadme] as $label => $markdown) {
        expect($markdown)
            ->not->toContain('RunnerFacade')
            ->not->toContain('Alama\\Arazzo\\Validator')
            ->not->toContain('alama/arazzo-core')
            ->not->toContain('arazzi-protocol-http')
            ->not->toContain('softcreatr/jsonpath')
            ->not->toContain('::create(')
            ->not->toContain('->execute(')
            ->not->toContain('$document->workflows[0]');
    }

    // Root README must list all 13 real php-arazzo/* packages and real CLI command `list-workflows`.
    $expectedPackages = [
        'php-arazzo/arazzo-contracts',
        'php-arazzo/arazzo-core',
        'php-arazzo/arazzo-engine',
        'php-arazzo/arazzo-runner',
        'php-arazzo/arazzo-document',
        'php-arazzo/arazzo-expression',
        'php-arazzo/arazzo-sources',
        'php-arazzo/arazzo-protocol-asyncapi',
        'php-arazzo/arazzo-protocol-http',
        'php-arazzo/arazzo-protocol-mqtt',
        'php-arazzo/arazzo-protocol-rpc',
        'php-arazzo/arazzo-protocol-soap',
        'php-arazzo/arazzo-cli',
    ];

    foreach ($expectedPackages as $packageName) {
        expect(str_contains($rootReadme, $packageName))->toBeTrue("README.md package table must list {$packageName}");
    }

    expect($rootReadme)
        ->toContain('list-workflows')
        ->not->toContain('`list`')
        ->toContain('Arazzo::document()')
        ->toContain('Document::make()')
        ->toContain('Runner::make()')
        ->toContain('HttpProtocol::make()')
        ->toContain('Sources::make()');

    expect($coreReadme)
        ->toContain('php-arazzo/arazzo-core')
        ->toContain('Arazzo::make()')
        ->toContain('Document::make()')
        ->toContain('Runner::make()')
        ->toContain('HttpProtocol::make()')
        ->toContain('firstWorkflow()')
        ->toContain('$result->status->value');

    $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-root-core-docs-'.bin2hex(random_bytes(8));
    mkdir($tmpDir, 0777, true);

    try {
        foreach (['README.md' => $rootReadme, 'packages/core/README.md' => $coreReadme] as $label => $markdown) {
            preg_match_all('/```php\r?\n(.*?)\r?\n```/s', $markdown, $matches);
            expect($matches[1])->not->toBeEmpty("Expected PHP code snippets in {$label}");

            foreach ($matches[1] as $index => $snippet) {
                $context = "{$label} snippet #{$index}";

                // 1. Lint PHP syntax via `php -l`
                $lintBody = preg_match('/^\s*<\?php\b/', $snippet) === 1
                    ? $snippet."\n"
                    : "<?php\n\ndeclare(strict_types=1);\n\n".$snippet."\n";
                $safeLabel = preg_replace('/[^a-z0-9]+/i', '_', $label);
                $file = $tmpDir.DIRECTORY_SEPARATOR."{$safeLabel}_{$index}.php";
                file_put_contents($file, $lintBody);

                $process = proc_open(
                    [PHP_BINARY, '-l', $file],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                expect($process)->not->toBeFalse();
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);

                expect(proc_close($process))->toBe(
                    0,
                    "PHP lint failed for {$context}:\n{$stdout}\n{$stderr}",
                );

                // 2. Verify all imported classes exist and are not @internal
                $imports = [];
                if (preg_match_all('/^\s*use\s+([^;\s]+)(?:\s+as\s+([A-Za-z_]\w*))?;/m', $snippet, $useMatches, PREG_SET_ORDER) > 0) {
                    foreach ($useMatches as $useMatch) {
                        $fqcn = ltrim($useMatch[1], '\\');
                        $alias = $useMatch[2] ?? basename(str_replace('\\', '/', $fqcn));
                        $imports[$alias] = $fqcn;

                        assertPublicApiClass($fqcn, $context);
                    }
                }

                // 3. Verify all `new ClassName(...)` instantiations reference existing, instantiable, public classes
                if (preg_match_all('/\bnew\s+([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*\(/', $snippet, $newMatches, PREG_SET_ORDER) > 0) {
                    foreach ($newMatches as $newMatch) {
                        $fqcn = resolveSnippetSymbol($newMatch[1], $imports);
                        $ref = assertPublicApiClass($fqcn, $context);
                        expect($ref->isInstantiable())->toBeTrue("{$fqcn} must be instantiable ({$context})");
                    }
                }

                // 4. Verify all static calls `ClassName::method(...)` and any top-level chained `->method(...)` calls
                if (preg_match_all('/([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)::([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $snippet, $staticMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($staticMatches as $staticMatch) {
                        $fqcn = resolveSnippetSymbol($staticMatch[1][0], $imports);
                        $ref = assertPublicApiClass($fqcn, $context);
                        $currentType = verifyStaticMethodCall($ref, $staticMatch[2][0], $context);

                        $openParenPos = $staticMatch[0][1] + strlen($staticMatch[0][0]) - 1;
                        $afterClose = skipBalancedParens($snippet, $openParenPos);
                        if ($afterClose !== null && $currentType !== null) {
                            foreach (extractTopLevelMethodChain($snippet, $afterClose) as $chainedMethod) {
                                if ($currentType !== null) {
                                    $currentType = verifyInstanceMethodCall($currentType, $chainedMethod, $context);
                                }
                            }
                        }
                    }
                }

                // 5. Track typed variable assignments and verify top-level chained instance method calls via Reflection
                $varTypes = [];
                $lines = preg_split('/\R/', $snippet) ?: [];
                $statement = '';

                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || str_starts_with($trimmed, '//')) {
                        continue;
                    }

                    $statement .= ($statement === '' ? '' : ' ').$trimmed;
                    if (!str_ends_with($trimmed, ';')) {
                        continue;
                    }

                    // Match `$var = Class::staticMethod(...)` with optional top-level `->method(...)` chain
                    if (preg_match('/^\$([A-Za-z_]\w*)\s*=\s*([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)::([A-Za-z_]\w*)\s*\(/', $statement, $assignStatic, PREG_OFFSET_CAPTURE) === 1) {
                        $targetVar = $assignStatic[1][0];
                        $fqcn = resolveSnippetSymbol($assignStatic[2][0], $imports);
                        $currentType = verifyStaticMethodCall(assertPublicApiClass($fqcn, $context), $assignStatic[3][0], $context);

                        $openParenPos = $assignStatic[0][1] + strlen($assignStatic[0][0]) - 1;
                        $afterClose = skipBalancedParens($statement, $openParenPos);
                        if ($afterClose !== null && $currentType !== null) {
                            foreach (extractTopLevelMethodChain($statement, $afterClose) as $chainedMethod) {
                                if ($currentType !== null) {
                                    $currentType = verifyInstanceMethodCall($currentType, $chainedMethod, $context);
                                }
                            }
                        }

                        if ($currentType !== null) {
                            $varTypes[$targetVar] = $currentType;
                        }
                    } elseif (preg_match('/^\$([A-Za-z_]\w*)\s*=\s*arazzo\s*\(\s*\)/', $statement, $assignHelper, PREG_OFFSET_CAPTURE) === 1) {
                        expect(function_exists('arazzo'))->toBeTrue("Helper function arazzo() must exist ({$context})");
                        $helperRef = new ReflectionFunction('arazzo');
                        $helperRet = $helperRef->getReturnType();
                        $currentType = $helperRet instanceof ReflectionNamedType && !$helperRet->isBuiltin()
                            ? $helperRet->getName()
                            : null;

                        $afterHelper = $assignHelper[0][1] + strlen($assignHelper[0][0]);
                        foreach (extractTopLevelMethodChain($statement, $afterHelper) as $chainedMethod) {
                            if ($currentType !== null) {
                                $currentType = verifyInstanceMethodCall($currentType, $chainedMethod, $context);
                            }
                        }

                        if ($currentType !== null) {
                            $varTypes[$assignHelper[1][0]] = $currentType;
                        }
                    } elseif (preg_match('/^\$([A-Za-z_]\w*)\s*=\s*\$([A-Za-z_]\w*)(?=\s*->)/', $statement, $assignVar, PREG_OFFSET_CAPTURE) === 1) {
                        $targetVar = $assignVar[1][0];
                        $sourceVar = $assignVar[2][0];
                        $currentType = $varTypes[$sourceVar] ?? null;
                        $afterVar = $assignVar[0][1] + strlen($assignVar[0][0]);

                        if ($currentType !== null) {
                            foreach (extractTopLevelMethodChain($statement, $afterVar) as $chainedMethod) {
                                if ($currentType !== null) {
                                    $currentType = verifyInstanceMethodCall($currentType, $chainedMethod, $context);
                                }
                            }
                        }

                        if ($currentType !== null) {
                            $varTypes[$targetVar] = $currentType;
                        }
                    }

                    $statement = '';
                }

                // 6. Verify any `$var->method()` calls on tracked variables anywhere in the snippet (e.g., inside `if (...)`)
                if (preg_match_all('/\$([A-Za-z_]\w*)->([A-Za-z_]\w*)\s*\(/', $snippet, $varCallMatches, PREG_SET_ORDER) > 0) {
                    foreach ($varCallMatches as $varCall) {
                        $varName = $varCall[1];
                        $methodName = $varCall[2];
                        if (isset($varTypes[$varName])) {
                            verifyInstanceMethodCall($varTypes[$varName], $methodName, $context);
                        }
                    }
                }
            }
        }
    } finally {
        foreach (glob($tmpDir.DIRECTORY_SEPARATOR.'*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tmpDir);
    }
});

it('it_requires_a_readme_in_every_publishable_package', function () {
    $repo = dirname(__DIR__, 2);

    $packageDirs = glob($repo.'/packages/*', GLOB_ONLYDIR) ?: [];
    expect(count($packageDirs))->toBe(13, 'Expected 13 live packages under packages/*');

    foreach ($packageDirs as $dir) {
        $pkg = basename($dir);
        $composerJson = json_decode((string) file_get_contents($dir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $packageName = (string) ($composerJson['name'] ?? '');

        // The `new`/`Class::member()` reflection checks below apply to the new
        // package READMEs; the 5 pre-existing READMEs are covered by the
        // `use`-import check above plus the existing root/core snippet test.
        $isNewPackage = in_array($pkg, ['contracts', 'engine', 'expression', 'protocol-asyncapi', 'protocol-http', 'protocol-mqtt', 'protocol-rpc', 'protocol-soap'], true);

        expect($packageName)->toStartWith('php-arazzo/', "packages/{$pkg}/composer.json name must start with php-arazzo/");

        $readmePath = $dir.'/README.md';
        expect(is_file($readmePath))->toBeTrue("packages/{$pkg}/README.md must exist");

        $readme = (string) file_get_contents($readmePath);
        expect(trim($readme))->not->toBe('', "packages/{$pkg}/README.md must not be empty");

        expect(str_contains($readme, $packageName))->toBeTrue(
            "packages/{$pkg}/README.md must name its package {$packageName}",
        );
        expect(str_contains($readme, './LICENSE.md'))->toBeTrue(
            "packages/{$pkg}/README.md must link ./LICENSE.md",
        );
        expect(str_contains($readme, '../../LICENSE.md'))->toBeFalse(
            "packages/{$pkg}/README.md must not link ../../LICENSE.md",
        );

        // Banned stale references must not appear in any package README.
        expect($readme)
            ->not->toContain('alama/arazzo-core')
            ->not->toContain('alama/laravel-arazzo')
            ->not->toContain('packages/evaluation');

        // Every README must contain a composer require command for its own package.
        expect(preg_match('/composer\s+(?:global\s+)?require\s+(?:--dev\s+)?'.preg_quote($packageName, '/').'\b/', $readme) === 1)
            ->toBeTrue("packages/{$pkg}/README.md must contain a composer require command for {$packageName}");

        // Every relative Markdown link must resolve inside the package.
        assertRelativeMarkdownLinksResolve($readme, $dir, "packages/{$pkg}/README.md");

        preg_match_all('/```php\r?\n(.*?)\r?\n```/s', $readme, $matches);
        expect($matches[1])->not->toBeEmpty("Expected PHP code snippets in packages/{$pkg}/README.md");

        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-pkg-readme-'.bin2hex(random_bytes(8));
        mkdir($tmpDir, 0777, true);

        try {
            foreach ($matches[1] as $index => $snippet) {
                $context = "packages/{$pkg}/README.md snippet #{$index}";

                // 1. Lint PHP syntax via `php -l`
                $lintBody = preg_match('/^\s*<\?php\b/', $snippet) === 1
                    ? $snippet."\n"
                    : "<?php\n\ndeclare(strict_types=1);\n\n".$snippet."\n";
                $file = $tmpDir.DIRECTORY_SEPARATOR."{$pkg}_{$index}.php";
                file_put_contents($file, $lintBody);

                $process = proc_open(
                    [PHP_BINARY, '-l', $file],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                expect($process)->not->toBeFalse();
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);

                expect(proc_close($process))->toBe(
                    0,
                    "PHP lint failed for {$context}:\n{$stdout}\n{$stderr}",
                );

                // 2. Verify every `use` import references an existing, public, non-@internal class.
                $imports = [];
                if (preg_match_all('/^\s*use\s+([^;\s]+)(?:\s+as\s+([A-Za-z_]\w*))?;/m', $snippet, $useMatches, PREG_SET_ORDER) > 0) {
                    foreach ($useMatches as $useMatch) {
                        $fqcn = ltrim($useMatch[1], '\\');
                        $alias = $useMatch[2] ?? basename(str_replace('\\', '/', $fqcn));
                        $imports[$alias] = $fqcn;
                        assertPublicApiClass($fqcn, $context);
                    }
                }

                // 3. Verify every `new Class(...)` instantiation references an existing, instantiable, public class.
                if ($isNewPackage && preg_match_all('/\bnew\s+([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*\(/', $snippet, $newMatches, PREG_SET_ORDER) > 0) {
                    foreach ($newMatches as $newMatch) {
                        $fqcn = resolveSnippetSymbol($newMatch[1], $imports);
                        $ref = assertPublicApiClass($fqcn, $context);
                        expect($ref->isInstantiable())->toBeTrue("{$fqcn} must be instantiable ({$context})");
                    }
                }

                // 4. Verify every `Class::member(...)` static call references an existing public class
                // and either an enum case / class constant or a public static method (incl. `__callStatic`
                // facade proxies declared via `@method static`).
                if ($isNewPackage && preg_match_all('/([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)::([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $snippet, $staticMatches, PREG_SET_ORDER) > 0) {
                    foreach ($staticMatches as $staticMatch) {
                        $fqcn = resolveSnippetSymbol($staticMatch[1], $imports);
                        $ref = assertPublicApiClass($fqcn, $context);
                        $method = $staticMatch[2];
                        if ($ref->hasConstant($method)) {
                            // Enum case or class constant (e.g. SpecVersion::V1_0) — public by nature.
                            continue;
                        }
                        verifyStaticMethodCall($ref, $method, $context);
                    }
                }
            }
        } finally {
            foreach (glob($tmpDir.DIRECTORY_SEPARATOR.'*.php') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir);
        }
    }
});

/**
 * Verify every relative Markdown link `[text](target)` in `$markdown` resolves to an existing path.
 */
function assertRelativeMarkdownLinksResolve(string $markdown, string $baseDir, string $label): void
{
    $withoutFences = (string) preg_replace('/```.*?```/s', '', $markdown);
    if (preg_match_all('/(?<!!)\[[^\]]+\]\(([^)]+)\)/', $withoutFences, $matches) === 0) {
        return;
    }

    foreach ($matches[1] as $rawTarget) {
        $target = trim($rawTarget);
        if (
            $target === ''
            || str_starts_with($target, '#')
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1
        ) {
            continue;
        }

        $pathOnly = explode('#', $target, 2)[0];
        $pathOnly = explode('?', $pathOnly, 2)[0];
        if ($pathOnly === '') {
            continue;
        }

        $resolved = $baseDir.DIRECTORY_SEPARATOR.$pathOnly;
        expect(file_exists($resolved))->toBeTrue(
            "Broken relative link '{$target}' in {$label} (expected {$resolved})",
        );
    }
}

/**
 * Verify each `## ` release block in CHANGELOG.md has no duplicate `### ` subsection headings.
 */
function assertNoDuplicateReleaseSectionHeadings(string $changelog): void
{
    $lines = preg_split('/\R/', $changelog) ?: [];
    $inFence = false;
    $currentRelease = null;
    $seenHeadings = [];

    foreach ($lines as $line) {
        if (preg_match('/^\s*```/', $line) === 1) {
            $inFence = !$inFence;

            continue;
        }

        if ($inFence) {
            continue;
        }

        if (preg_match('/^##\s+(.+)$/', $line, $releaseMatch) === 1) {
            $currentRelease = trim($releaseMatch[1]);
            $seenHeadings = [];

            continue;
        }

        if ($currentRelease !== null && preg_match('/^###\s+(.+)$/', $line, $sectionMatch) === 1) {
            $heading = strtolower(trim($sectionMatch[1]));
            expect(in_array($heading, $seenHeadings, true))->toBeFalse(
                "Duplicate '### ".trim($sectionMatch[1])."' heading under release '{$currentRelease}' in CHANGELOG.md",
            );
            $seenHeadings[] = $heading;
        }
    }
}

it('it_ships_security_contributing_and_code_of_conduct_files', function () {
    $repo = dirname(__DIR__, 2);

    $requiredFiles = ['SECURITY.md', 'CONTRIBUTING.md', 'CODE_OF_CONDUCT.md'];
    $contents = [];

    foreach ($requiredFiles as $file) {
        $path = $repo.'/'.$file;
        expect(is_file($path))->toBeTrue("{$file} must exist at repository root");

        $body = (string) file_get_contents($path);
        expect(trim($body))->not->toBe('', "{$file} must not be empty");
        assertRelativeMarkdownLinksResolve($body, $repo, $file);

        $contents[$file] = $body;
    }

    expect($contents['SECURITY.md'])
        ->toContain('1.0.x')
        ->toContain('https://github.com/PHP-Arazzo/php-arazzo/security/advisories/new')
        ->toContain('mohammedalsayed9688@gmail.com')
        ->toContain('YAML')
        ->toContain('SSRF')
        ->toContain('XML')
        ->toContain('ReDoS');

    expect($contents['CONTRIBUTING.md'])
        ->toContain('8.4')
        ->toContain('composer install')
        ->toContain('composer run test-e2e')
        ->toContain('composer run test-fast')
        ->toContain('composer run analyse')
        ->toContain('composer run phpmd')
        ->toContain('vendor/bin/pint')
        ->toContain('composer run check-baselines')
        ->toContain('docs/CODING-STANDARDS.md')
        ->toContain('CODE_OF_CONDUCT.md');

    expect($contents['CODE_OF_CONDUCT.md'])
        ->toContain('Contributor Covenant')
        ->toContain('2.1')
        ->toContain('mohammedalsayed9688@gmail.com');
});

it('it_keeps_changelog_and_upgrading_aligned_with_php_arazzo', function () {
    $repo = dirname(__DIR__, 2);

    $changelogPath = $repo.'/CHANGELOG.md';
    $upgradingPath = $repo.'/packages/core/UPGRADING.md';

    expect(is_file($changelogPath))->toBeTrue('CHANGELOG.md must exist at repository root')
        ->and(is_file($upgradingPath))->toBeTrue('packages/core/UPGRADING.md must exist');

    $changelog = (string) file_get_contents($changelogPath);
    $upgrading = (string) file_get_contents($upgradingPath);

    expect(trim($changelog))->not->toBe('')
        ->and(trim($upgrading))->not->toBe('');

    foreach (['CHANGELOG.md' => $changelog, 'packages/core/UPGRADING.md' => $upgrading] as $label => $markdown) {
        expect($markdown)
            ->not->toContain('alama/laravel-arazzo')
            ->not->toContain('alama/arazzo-core')
            ->not->toContain('Alama\\LaravelArazzo')
            ->not->toContain('packages/laravel')
            ->not->toContain('php-arazzo/arazzo-evaluation');
    }

    assertRelativeMarkdownLinksResolve($changelog, $repo, 'CHANGELOG.md');
    assertRelativeMarkdownLinksResolve($upgrading, $repo.'/packages/core', 'packages/core/UPGRADING.md');
    assertNoDuplicateReleaseSectionHeadings($changelog);

    // CHANGELOG.md must cover every live package under packages/* (12 packages).
    $packageDirs = glob($repo.'/packages/*', GLOB_ONLYDIR) ?: [];
    expect(count($packageDirs))->toBe(13, 'Expected 13 live packages under packages/*');

    foreach ($packageDirs as $dir) {
        $composerJson = json_decode((string) file_get_contents($dir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $packageName = (string) ($composerJson['name'] ?? '');
        expect($packageName)->toStartWith('php-arazzo/')
            ->and(str_contains($changelog, $packageName))->toBeTrue(
                "CHANGELOG.md must reference live package {$packageName}",
            );
    }

    // [Unreleased] section must be populated with milestone entries.
    expect(preg_match('/^## \[Unreleased\]\R+(.*?)(?=^## \[|\z)/ms', $changelog, $unreleasedMatch) === 1)
        ->toBeTrue('CHANGELOG.md must contain a ## [Unreleased] section');
    $unreleasedBody = trim($unreleasedMatch[1] ?? '');
    expect(preg_match('/^- /m', $unreleasedBody) === 1)
        ->toBeTrue('CHANGELOG.md [Unreleased] section must list bullet items');

    expect($upgrading)
        ->toContain('php-arazzo/arazzo-core')
        ->toContain('^8.4');
});
