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
        ->toContain('composer run phpmd');

    $claude = (string) file_get_contents($repo.'/CLAUDE.md');
    expect($claude)->toContain('docs/WINDOWS.md');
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
