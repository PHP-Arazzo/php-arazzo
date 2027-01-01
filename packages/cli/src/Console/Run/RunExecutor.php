<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Runner\RunnerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Coordinates configuration resolution, preflight validation, policy assembly,
 * runner dispatch, and unified multi-format output rendering for `arazzo run`.
 *
 * @internal
 */
final readonly class RunExecutor
{
    public function __construct(
        private RunPreflight $preflight = new RunPreflight(),
        private RunContextFactory $contextFactory = new RunContextFactory(),
        private RunOutputEmitter $emitter = new RunOutputEmitter(),
    ) {}

    public function execute(
        InputInterface $input,
        OutputInterface $output,
        ArazzoFactory $arazzo,
        ?RunnerInterface $runner = null,
        ?DocumentInterface $document = null,
    ): int {
        $ctx = $this->contextFactory->create($input, $output, $arazzo);
        if (is_int($ctx)) {
            return $ctx;
        }

        return $this->executeWithContext($ctx, $runner, $document);
    }

    private function executeWithContext(
        RunExecutionContext $ctx,
        ?RunnerInterface $runner,
        ?DocumentInterface $document,
    ): int {
        if ($ctx->noDeps() && $ctx->stepId() === null) {
            $this->emitter->emitErrors($ctx, '', [[
                'code' => 'cli.invalid_step_flags',
                'message' => 'The "--no-deps" option requires "--step" to be specified.',
                'path' => '',
            ]]);

            return $ctx->usageExit();
        }

        $documentFacade = $this->contextFactory->configResolver()->resolveDocumentFacade($ctx->arazzo, $ctx->config, $document);
        $arazzoDoc = $this->preflight->load($documentFacade, $ctx);
        if ($arazzoDoc === null) {
            return $ctx->usageExit();
        }

        $workflow = $this->preflight->resolveWorkflow($arazzoDoc, $ctx);
        if ($workflow === null) {
            return $ctx->usageExit();
        }

        $inputs = $this->preflight->resolveInputs($documentFacade, $arazzoDoc, $workflow, $ctx);
        if ($inputs === null) {
            return $ctx->usageExit();
        }

        return $this->dispatchWorkflow($ctx, $runner, $arazzoDoc, (string) $workflow->workflowId, $inputs);
    }

    /**
     * @param  array<string, mixed>  $inputs
     */
    private function dispatchWorkflow(
        RunExecutionContext $ctx,
        ?RunnerInterface $runner,
        ArazzoDocument $arazzoDoc,
        string $workflowId,
        array $inputs,
    ): int {
        try {
            $activeRunner = $this->contextFactory->configResolver()->prepareRunner($ctx, $runner);
            $stepId = $ctx->stepId();
            $result = $this->preflight->inDocumentDirectory($ctx->file(), static fn () => $stepId !== null
                ? $activeRunner->runStep($arazzoDoc, $stepId, $inputs, $workflowId)
                : $activeRunner->run($arazzoDoc, $workflowId, $inputs));
        } catch (Throwable $exception) {
            return $this->emitter->emitThrowable($ctx, $exception, $workflowId);
        }

        return $this->emitter->emitResult($ctx, $result);
    }
}
