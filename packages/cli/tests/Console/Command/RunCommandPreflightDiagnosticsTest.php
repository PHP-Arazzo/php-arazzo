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

test('it_renders_preflight_error_details_on_failure', function (): void {
    $runner = new class() implements RunnerInterface
    {
        public function run(
            ArazzoDocument $document,
            string $workflowId,
            array $inputs = [],
            ?ExecutionPolicy $policy = null,
        ): WorkflowExecutionResult {
            $result = new ValidationResult(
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
            );

            throw PreflightFailureException::fromResult($result);
        }

        public function runStep(
            ArazzoDocument $document,
            string $stepId,
            array $inputs = [],
            ?string $workflowId = null,
            ?ExecutionPolicy $policy = null,
        ): WorkflowExecutionResult {
            throw new LogicException('Not implemented');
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

    $tester = new CommandTester(new RunCommand(runner: $runner));
    $tester->execute([
        'file' => __DIR__.'/../../fixtures/loader/minimal.yaml',
    ]);

    $display = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($display)->toContain('Preflight validation failed with 2 error(s).')
        ->and($display)->toContain('runner.unresolved_operation')
        ->and($display)->toContain('Operation "api.missingOp" could not be resolved.')
        ->and($display)->toContain('/workflows/0/steps/0/operationId')
        ->and($display)->toContain('runner.missing_input')
        ->and($display)->toContain('Required workflow input "token" was not provided.')
        ->and($display)->toContain('runner.deprecated_source')
        ->and($display)->toContain('Source "api" uses a deprecated version.')
        ->and($display)->toContain('/sourceDescriptions/0');
});
