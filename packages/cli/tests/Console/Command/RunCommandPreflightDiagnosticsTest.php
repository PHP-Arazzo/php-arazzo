<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Contracts\Validation\Warning;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\RunnerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @param  callable(ArazzoDocument): ValidationResult  $resultFactory
 */
function createPreflightFailingRunner(callable $resultFactory): RunnerInterface
{
    return new class($resultFactory) implements RunnerInterface
    {
        /** @param callable(ArazzoDocument): ValidationResult $resultFactory */
        public function __construct(private readonly mixed $resultFactory) {}

        public function run(
            ArazzoDocument $document,
            string $workflowId,
            array $inputs = [],
            ?ExecutionPolicy $policy = null,
        ): WorkflowExecutionResult {
            throw PreflightFailureException::fromResult(($this->resultFactory)($document));
        }

        public function runStep(
            ArazzoDocument $document,
            string $stepId,
            array $inputs = [],
            ?string $workflowId = null,
            ?ExecutionPolicy $policy = null,
        ): WorkflowExecutionResult {
            throw PreflightFailureException::fromResult(($this->resultFactory)($document));
        }

        public function preflight(
            ArazzoDocument $document,
            ?string $workflowId = null,
            array $inputs = [],
            ?string $stepId = null,
        ): ValidationResult {
            throw new LogicException('Not implemented');
        }

        public function withPolicy(ExecutionPolicy $policy): static
        {
            return $this;
        }

        public function withExecutor(OperationExecutorPluginInterface $executor): static
        {
            return $this;
        }

        public function withEventDispatcher(EventDispatcherInterface $dispatcher): static
        {
            return $this;
        }

        public function withLogger(LoggerInterface $logger): static
        {
            return $this;
        }

        public function withTracer(TracerInterface $tracer): static
        {
            return $this;
        }

        public function withClock(ClockInterface $clock): static
        {
            return $this;
        }
    };
}

test('it_renders_preflight_error_details_on_failure', function (): void {
    $runner = createPreflightFailingRunner(static fn (ArazzoDocument $document): ValidationResult => new ValidationResult(
        document: $document,
        errors: [
            new Error(
                code: 'runner.unresolved_operation',
                message: 'Operation "api.missingOp" could not be resolved.',
                path: '/workflows/0/steps/0/operationId',
            ),
            new Error(
                code: 'runner.missing_input',
                message: 'Required workflow input "token" was not provided.',
                path: '',
            ),
        ],
        warnings: [
            new Warning(
                code: 'runner.deprecated_source',
                message: 'Source "api" uses a deprecated version.',
                path: '/sourceDescriptions/0',
            ),
        ],
    ));

    $tester = new CommandTester(new RunCommand(runner: $runner));
    $tester->execute([
        'file' => __DIR__.'/../../fixtures/loader/minimal.yaml',
    ]);

    $lines = explode("\n", str_replace("\r\n", "\n", trim($tester->getDisplay())));

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($lines)->toBe([
            'Preflight validation failed with 2 error(s).',
            'Errors:',
            '  [runner.unresolved_operation] Operation "api.missingOp" could not be resolved. /workflows/0/steps/0/operationId',
            '  [runner.missing_input] Required workflow input "token" was not provided.',
            'Warnings:',
            '  [runner.deprecated_source] Source "api" uses a deprecated version. /sourceDescriptions/0',
        ]);
});

test('it_escapes_console_formatting_tags_in_preflight_diagnostics', function (): void {
    $runner = createPreflightFailingRunner(static fn (ArazzoDocument $document): ValidationResult => new ValidationResult(
        document: $document,
        errors: [
            new Error(
                code: 'runner.<error>',
                message: 'Invalid literal tag <info>a</comment> in payload.',
                path: '/workflows/<error>/0',
            ),
        ],
        warnings: [],
    ));

    $tester = new CommandTester(new RunCommand(runner: $runner));
    $tester->execute([
        'file' => __DIR__.'/../../fixtures/loader/minimal.yaml',
    ]);

    $lines = explode("\n", str_replace("\r\n", "\n", trim($tester->getDisplay())));

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($lines)->toBe([
            'Preflight validation failed with 1 error(s).',
            'Errors:',
            '  [runner.<error>] Invalid literal tag <info>a</comment> in payload. /workflows/<error>/0',
        ]);
});

test('it_renders_preflight_error_details_on_targeted_step_failure', function (): void {
    $runner = createPreflightFailingRunner(static fn (ArazzoDocument $document): ValidationResult => new ValidationResult(
        document: $document,
        errors: [
            new Error(
                code: 'runner.unresolved_operation',
                message: 'Step "s1" operation could not be resolved.',
                path: '/workflows/0/steps/0/operationId',
            ),
        ],
        warnings: [],
    ));

    $tester = new CommandTester(new RunCommand(runner: $runner));
    $tester->execute([
        'file' => __DIR__.'/../../fixtures/loader/minimal.yaml',
        '--step' => 's1',
    ]);

    $lines = explode("\n", str_replace("\r\n", "\n", trim($tester->getDisplay())));

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($lines)->toBe([
            'Preflight validation failed with 1 error(s).',
            'Errors:',
            '  [runner.unresolved_operation] Step "s1" operation could not be resolved. /workflows/0/steps/0/operationId',
        ]);
});
