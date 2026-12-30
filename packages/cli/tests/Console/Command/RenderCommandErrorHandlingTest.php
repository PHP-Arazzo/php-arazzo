<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Console\Command\RenderCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

const RENDER_FIXTURE = __DIR__.'/../../fixtures/loader/minimal.yaml';

function renderErrorTester(): CommandTester
{
    return new CommandTester(new RenderCommand());
}

it('fails on an unknown workflow without writing output', function (): void {
    $out = sys_get_temp_dir().'/arazzo-render-err-'.uniqid().'.md';

    try {
        $tester = renderErrorTester();
        $tester->execute([
            'file' => RENDER_FIXTURE,
            '--workflow' => 'nope',
            '--output' => $out,
        ]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('"nope"')
            ->and($tester->getDisplay())->toContain('wf')
            ->and($tester->getDisplay())->toContain('Available workflows');
    } finally {
        @unlink($out);
    }

    expect(file_exists($out))->toBeFalse();
});

it('fails on an unwritable or nonexistent output path without PHP warnings', function (): void {
    $out = '/nonexistent/arazzo-render-dir/doc.md';

    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_FIXTURE,
        '--output' => $out,
    ]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain($out)
        ->and($tester->getDisplay())->toContain('Failed to write output')
        ->and($tester->getDisplay())->not->toContain('failed to open stream');

    expect(file_exists($out))->toBeFalse();
});

it('fails when --output points to an existing directory', function (): void {
    $tester = renderErrorTester();
    $tester->execute([
        'file' => RENDER_FIXTURE,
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
            'file' => RENDER_FIXTURE,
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
            'file' => RENDER_FIXTURE,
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
