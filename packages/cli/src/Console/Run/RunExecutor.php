<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Runner\RunnerInterface;
use Symfony\Component\Console\Command\Command;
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
        private readonly RunConfigResolver $configResolver = new RunConfigResolver(),
    ) {}

    public function execute(
        InputInterface $input,
        OutputInterface $output,
        ArazzoFactory $arazzo,
        ?RunnerInterface $runner = null,
        ?DocumentInterface $document = null,
    ): int {
        $isJson = $input->hasOption('json') && (bool) $input->getOption('json');

        try {
            $config = $this->configResolver->load($input, $output, $isJson);
        } catch (CliConfigException $exception) {
            return $this->renderer->renderConfigFailure($output, $exception, $isJson);
        }

        $ctx = new RunExecutionContext($input, $output, $arazzo, $config, $isJson);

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

        $documentFacade = $this->configResolver->resolveDocumentFacade($ctx->arazzo, $ctx->config, $document);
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
            $activeRunner = $this->configResolver->prepareRunner($ctx, $runner);
            $previousCwd = $this->enterDocumentDir($ctx->file());
            $stepId = $ctx->stepId();
            $result = $stepId !== null
                ? $activeRunner->runStep($arazzoDoc, $stepId, $inputs, $workflowId)
                : $activeRunner->run($arazzoDoc, $workflowId, $inputs);
        } catch (Throwable $exception) {
            return $this->renderer->renderExecutionFailure($ctx, $exception, $workflowId);
        } finally {
            $this->restoreDirectory($previousCwd);
        }

        $this->renderer->renderResult($ctx->output, $result, $ctx->isJson, (bool) $ctx->input->getOption('parallel'));

        return $result->isSucceeded() ? Command::SUCCESS : Command::FAILURE;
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
