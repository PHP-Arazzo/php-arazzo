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
 * runner dispatch, and text/JSON output rendering for `arazzo run`.
 *
 * @internal
 */
final class RunExecutor
{
    public function __construct(
        private readonly RunPreflight $preflight = new RunPreflight(),
        private readonly RunOutputRenderer $renderer = new RunOutputRenderer(),
        private readonly RunReportWriter $reportWriter = new RunReportWriter(),
        private readonly RunContextFactory $contextFactory = new RunContextFactory(),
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
            return $this->renderer->renderStepFlagsFailure($ctx);
        }

        $documentFacade = $this->contextFactory->configResolver()->resolveDocumentFacade($ctx->arazzo, $ctx->config, $document);
        $arazzoDoc = $this->preflight->load($documentFacade, $ctx->file(), $ctx->output, $ctx->isJson);
        if ($arazzoDoc === null) {
            return $ctx->usageExit();
        }

        $workflow = $this->preflight->resolveWorkflow($arazzoDoc, $ctx->stepId(), $ctx->workflowId(), $ctx->output, $ctx->isJson);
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
        $previousCwd = null;

        try {
            $activeRunner = $this->contextFactory->configResolver()->prepareRunner($ctx, $runner);
            $previousCwd = $this->enterDocumentDir($ctx->file());
            $stepId = $ctx->stepId();
            $result = $stepId !== null
                ? $activeRunner->runStep($arazzoDoc, $stepId, $inputs, $workflowId)
                : $activeRunner->run($arazzoDoc, $workflowId, $inputs);
        } catch (Throwable $exception) {
            return $this->reportWriter->renderExecutionFailure($ctx, $exception, $workflowId, $this->renderer);
        } finally {
            $this->restoreDirectory($previousCwd);
        }

        return $this->reportWriter->renderAndWriteResult($ctx, $result, $this->renderer);
    }

    /**
     * Temporarily switches to the document's parent directory so protocol
     * resolvers can load relative `sourceDescriptions[*].url` paths.
     */
    private function enterDocumentDir(string $file): ?string
    {
        $previousCwd = getcwd();
        $docDir = dirname($file);

        if ($previousCwd === false || $docDir === '' || $docDir === '.' || !is_dir($docDir)) {
            return null;
        }

        return chdir($docDir) ? $previousCwd : null;
    }

    private function restoreDirectory(?string $previousCwd): void
    {
        if ($previousCwd !== null) {
            chdir($previousCwd);
        }
    }
}
