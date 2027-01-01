<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Console\Run\RunOutputRenderer;
use Alama\Arazzo\Cli\Console\Run\UnixProcessControl;
use Symfony\Component\Console\Output\BufferedOutput;

test('UnixProcessControl runs signal-masked callbacks and returns diagnostics cross-platform', function (): void {
    $control = new UnixProcessControl();

    $result = $control->withMaskedSignals(static fn (): string => 'ok');
    $diagnostics = $control->diagnostics();

    expect($result)->toBe('ok')
        ->and($diagnostics)->toHaveKeys(['os', 'signalMask', 'childWait', 'qosClass'])
        ->and($diagnostics['os'])->toBe(PHP_OS_FAMILY)
        ->and($control->waitForChild(0))->toBeNull()
        ->and($control->waitForChild(-1))->toBeNull();

    if (PHP_OS_FAMILY === 'Windows') {
        expect($control->isSignalMaskSupported())->toBeFalse()
            ->and($control->isChildWaitSupported())->toBeFalse()
            ->and($control->isQosSupported())->toBeFalse()
            ->and($control->currentQosClass())->toBeNull();
    } else {
        expect($control->isSignalMaskSupported())->toBe(function_exists('pcntl_sigprocmask'))
            ->and($control->isChildWaitSupported())->toBe(function_exists('pcntl_waitid'))
            ->and($control->isQosSupported())->toBe(function_exists('pcntl_getqos_class'));
    }

    if (PHP_OS_FAMILY === 'Darwin' && function_exists('pcntl_getqos_class')) {
        expect($control->currentQosClass())->toBeString()->not->toBe('');
    }
});

test('UnixProcessControl waitForChild reaps an exited Unix child process via pcntl_waitid', function (): void {
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('pcntl_fork') || !function_exists('pcntl_waitid')) {
        $this->markTestSkipped('Unix pcntl_fork and pcntl_waitid required');
    }

    $pid = pcntl_fork();
    expect($pid)->toBeGreaterThanOrEqual(0);

    if ($pid === 0) {
        exit(0);
    }

    $control = new UnixProcessControl();
    $info = $control->waitForChild($pid, blocking: true);

    expect($info)->not->toBeNull()
        ->and($info['pid'] ?? null)->toBe($pid)
        ->and($info['status'] ?? null)->toBe(0);
});

test('RunOutputRenderer renders cross-platform verbose process diagnostics cleanly', function (): void {
    $renderer = new RunOutputRenderer();
    $output = new BufferedOutput();

    $renderer->renderProcessInfo($output, [
        'os' => 'Windows',
        'signalMask' => false,
        'childWait' => false,
        'qosClass' => null,
    ]);

    expect($output->fetch())->toContain('process: os=Windows signal_mask=off child_wait=off qos=n/a');
});
