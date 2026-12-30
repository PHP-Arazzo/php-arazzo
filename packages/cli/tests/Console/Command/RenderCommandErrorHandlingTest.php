<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Console\Command\RenderCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

const RENDER_ERROR_FIXTURE = __DIR__.'/../../fixtures/loader/minimal.yaml';
const RENDER_EMPTY_WORKFLOWS_FIXTURE = __DIR__.'/../../fixtures/loader/empty-workflows.yaml';

function renderErrorTester(): CommandTester
{
    return new CommandTester(new RenderCommand());
}

it('fails on an unknown workflow without writing output', function (): void {
    $out = sys_get_temp_dir().'/arazzo-render-err-'.uniqid().'.md';

    try {
        $tester = renderErrorTester();
        $tester->execute([
            'file' => RENDER_ERROR_FIXTURE,
            '--workflow' => 'nope',
            '--output' => $out,
        ]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('"nope"')
            ->and($tester->getDisplay())->toContain('wf')
            ->and($tester->getDisplay())->toContain('Available workflows')
            ->and(file_exists($out))->toBeFalse();
    } finally {
        @unlink($out);
    }
});

it('fails on an unknown workflow when rendering mermaid', function (): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_ERROR_FIXTURE,
        '--format' => 'mermaid',
        '--workflow' => 'nope',
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('"nope"')
        ->and($tester->getDisplay())->toContain('Available workflows: wf')
        ->and($tester->getDisplay())->not->toContain('flowchart TD');
});

it('fails on an empty --workflow value across formats', function (string $format): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_ERROR_FIXTURE,
        '--format' => $format,
        '--workflow' => '',
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Workflow "" not found')
        ->and($tester->getDisplay())->toContain('Available workflows: wf')
        ->and($tester->getDisplay())->not->toContain('flowchart TD');
})->with(['markdown', 'mermaid']);

it('fails on a whitespace-only --workflow value across formats', function (string $format): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_ERROR_FIXTURE,
        '--format' => $format,
        '--workflow' => '   ',
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Workflow "   " not found')
        ->and($tester->getDisplay())->toContain('Available workflows: wf')
        ->and($tester->getDisplay())->not->toContain('flowchart TD');
})->with(['markdown', 'mermaid']);

it('formats empty available workflows cleanly when a document has no workflows', function (): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_EMPTY_WORKFLOWS_FIXTURE,
        '--workflow' => 'nope',
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Workflow "nope" not found')
        ->and($tester->getDisplay())->toContain('Available workflows: (none)');
});

it('fails on an empty --output path', function (): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_ERROR_FIXTURE,
        '--output' => '',
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Output path must not be empty.');
});

it('fails cleanly when --output contains null bytes', function (): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_ERROR_FIXTURE,
        '--output' => sys_get_temp_dir()."/arazzo-null\0byte.md",
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Output path must not contain null bytes.');
});

it('fails on an unwritable or nonexistent output path without PHP warnings', function (): void {
    $missingDir = sys_get_temp_dir().'/arazzo-missing-'.uniqid();
    $out = $missingDir.'/doc.md';
    $warnings = [];

    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $tester = renderErrorTester();
        $tester->execute([
            'file' => RENDER_ERROR_FIXTURE,
            '--output' => $out,
        ]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain($missingDir)
            ->and($tester->getDisplay())->toContain('not writable')
            ->and($tester->getDisplay())->not->toContain('failed to open stream')
            ->and($warnings)->toBe([])
            ->and(file_exists($out))->toBeFalse();
    } finally {
        restore_error_handler();
    }
});

it('fails when --output targets an existing read-only file without PHP warnings', function (): void {
    $out = sys_get_temp_dir().'/arazzo-render-ro-'.uniqid().'.md';
    file_put_contents($out, 'existing');
    chmod($out, 0444);

    if (is_writable($out)) {
        chmod($out, 0644);
        @unlink($out);
        test()->markTestSkipped('Current user can write to read-only files.');
    }

    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $tester = renderErrorTester();
        $tester->execute([
            'file' => RENDER_ERROR_FIXTURE,
            '--output' => $out,
        ]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('Output path is not writable')
            ->and($tester->getDisplay())->toContain($out)
            ->and($warnings)->toBe([])
            ->and(file_get_contents($out))->toBe('existing');
    } finally {
        restore_error_handler();
        @chmod($out, 0644);
        @unlink($out);
    }
});

it('fails when --output points to an existing directory', function (): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_ERROR_FIXTURE,
        '--output' => sys_get_temp_dir(),
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('is a directory')
        ->and($tester->getDisplay())->toContain(sys_get_temp_dir());
});

it('renders valid markdown to a file with an existing workflow', function (): void {
    $out = sys_get_temp_dir().'/arazzo-render-ok-'.uniqid().'.md';

    try {
        $tester = renderErrorTester();
        $tester->execute([
            'file' => RENDER_ERROR_FIXTURE,
            '--workflow' => 'wf',
            '--format' => 'markdown',
            '--output' => $out,
        ]);

        expect($tester->getStatusCode())->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('written')
            ->and(file_get_contents($out))->toContain('wf');
    } finally {
        @unlink($out);
    }
});

it('renders valid mermaid to a file with an existing workflow', function (): void {
    $out = sys_get_temp_dir().'/arazzo-render-ok-'.uniqid().'.mmd';

    try {
        $tester = renderErrorTester();
        $tester->execute([
            'file' => RENDER_ERROR_FIXTURE,
            '--workflow' => 'wf',
            '--format' => 'mermaid',
            '--output' => $out,
        ]);

        expect($tester->getStatusCode())->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('written')
            ->and(file_get_contents($out))->toContain('flowchart TD');
    } finally {
        @unlink($out);
    }
});
