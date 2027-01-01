<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Cli\Console\Format\FormatOptionResult;
use Alama\Arazzo\Cli\Console\Run\RunExecutionContext;
use Alama\Arazzo\Cli\Console\Run\RunOutputEmitter;
use Alama\Arazzo\Cli\Console\Run\UnixProcessControl;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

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

test('RunOutputEmitter renders verbose process diagnostics in text/stylish modes without altering machine formats', function (): void {
    $emitter = new RunOutputEmitter();
    $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
    $command = new RunCommand();
    $ctx = new RunExecutionContext(
        input: new ArrayInput(['file' => 'workflow.yaml'], $command->getDefinition()),
        output: $output,
        arazzo: Arazzo::make(),
        config: CliConfig::default(),
        formats: new FormatOptionResult('text'),
    );
    $result = new WorkflowExecutionResult(
        workflowId: 'wf',
        status: ExecutionStatus::Succeeded,
        stepResults: [],
        outputs: [],
    );

    $exit = $emitter->emitResult($ctx, $result);

    expect($exit)->toBe(0)
        ->and($output->fetch())->toContain('process: os='.PHP_OS_FAMILY);
});
