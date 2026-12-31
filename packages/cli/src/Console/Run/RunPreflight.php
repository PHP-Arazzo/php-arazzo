<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Runner\Preflight\StepPreflightValidator;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Loads an Arazzo document and runs preflight workflow, input, and dependency checks
 * for `arazzo run` before any network request is dispatched.
 *
 * @internal
 */
final readonly class RunPreflight
{
    public function __construct(
        private RunJsonRenderer $jsonRenderer = new RunJsonRenderer(),
    ) {}

    public function load(
        DocumentInterface $facade,
        string $file,
        OutputInterface $output,
        bool $json = false,
    ): ?ArazzoDocument {
        try {
            return $facade->load($file);
        } catch (ArazzoException $e) {
            if ($json) {
                $this->jsonRenderer->renderThrowable($output, $e, 'document.parse_error');
            } else {
                $output->writeln('<error>PARSE ERROR</error> '.$e->getMessage());
            }

            return null;
        }
    }

    public function resolveWorkflow(
        ArazzoDocument $document,
        ?string $stepId,
        ?string $workflowId,
        OutputInterface $output,
        bool $json = false,
    ): ?Workflow {
        if ($stepId !== null) {
            try {
                return (new StepPreflightValidator())->resolveTargetWorkflow($document, $stepId, $workflowId);
            } catch (ArazzoException $e) {
                $this->emitPreflightError($output, $json, $e->codeId !== '' ? $e->codeId : 'runner.unknown_step', $e->getMessage(), $workflowId ?? '');

                return null;
            }
        }

        $workflow = $workflowId !== null
            ? $document->findWorkflow($workflowId)
            : $document->firstWorkflow();

        if ($workflow === null) {
            $this->emitPreflightError($output, $json, 'runner.unknown_workflow', sprintf("unknown workflow '%s'", (string) $workflowId), (string) $workflowId);

            return null;
        }

        return $workflow;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveInputs(
        DocumentInterface $facade,
        ArazzoDocument $doc,
        Workflow $workflow,
        RunExecutionContext $ctx,
    ): ?array {
        $json = $ctx->isJson;
        /** @var string|null $rawInput */
        $rawInput = $ctx->input->getOption('input');
        $inputs = $this->parseInputs($rawInput, $ctx->output, $json, (string) $workflow->workflowId);
        if ($inputs === null) {
            return null;
        }

        $preflightResult = $facade->validateInputs($doc, (string) $workflow->workflowId, $inputs);
        if (!$preflightResult->isValid()) {
            $this->emitValidationErrors($ctx->output, $preflightResult->errors, $json, (string) $workflow->workflowId);

            return null;
        }

        $inputs = $preflightResult->inputs;
        $stepId = $ctx->stepId();

        if ($stepId !== null && $ctx->noDeps()) {
            $depErrors = $this->collectDepErrors($doc, $stepId, (string) $workflow->workflowId, $inputs);
            if ($depErrors !== []) {
                $this->emitDepErrors($ctx->output, $depErrors, $json, (string) $workflow->workflowId);

                return null;
            }
        }

        return $inputs;
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @return list<Error>
     */
    private function collectDepErrors(
        ArazzoDocument $doc,
        string $stepId,
        string $workflowId,
        array $inputs,
    ): array {
        /** @var list<Error> $depErrors */
        $depErrors = [];
        (new StepPreflightValidator())->validateStepDependencies($doc, $stepId, $workflowId, $inputs, $depErrors);

        return $depErrors;
    }

    /**
     * @param  list<Error>  $depErrors
     */
    private function emitDepErrors(OutputInterface $output, array $depErrors, bool $json, string $workflowId): void
    {
        if ($json) {
            $this->emitValidationErrors($output, $depErrors, true, $workflowId);

            return;
        }

        foreach ($depErrors as $error) {
            $output->writeln('<error>'.$error->message.'</error>');
        }
        $output->writeln('<comment>Supply the value via --input or remove --no-deps.</comment>');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseInputs(?string $rawInput, OutputInterface $output, bool $json, string $workflowId): ?array
    {
        if (!is_string($rawInput) || $rawInput === '') {
            return [];
        }

        $jsonContent = $this->readInputJson($rawInput, $output, $json, $workflowId);
        if ($jsonContent === null) {
            return null;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($jsonContent, true);

        if (!is_array($decoded)) {
            $this->emitPreflightError($output, $json, 'cli.invalid_input', '--input must be a JSON object or @file containing one', $workflowId);

            return null;
        }

        return $decoded;
    }

    private function readInputJson(string $rawInput, OutputInterface $output, bool $json, string $workflowId): ?string
    {
        if (!str_starts_with($rawInput, '@')) {
            return $rawInput;
        }

        $path = substr($rawInput, 1);
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            $this->emitPreflightError($output, $json, 'cli.input_file_unreadable', 'Input file not found or not readable: '.$path, $workflowId);

            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            $this->emitPreflightError($output, $json, 'cli.input_file_unreadable', 'Input file not found or not readable: '.$path, $workflowId);

            return null;
        }

        return $contents;
    }

    /**
     * @param  list<Error>  $errors
     */
    private function emitValidationErrors(OutputInterface $output, array $errors, bool $json, string $workflowId): void
    {
        if ($json) {
            $mapped = array_map(
                static fn (Error $error): array => ['code' => $error->code, 'message' => $error->message, 'path' => $error->path],
                $errors,
            );
            $this->jsonRenderer->renderErrors($output, $mapped, $workflowId);

            return;
        }

        foreach ($errors as $error) {
            $output->writeln('<error>'.$error->message.'</error>');
        }
    }

    private function emitPreflightError(OutputInterface $output, bool $json, string $code, string $message, string $workflowId): void
    {
        if ($json) {
            $this->jsonRenderer->renderErrors($output, [['code' => $code, 'message' => $message, 'path' => '']], $workflowId);

            return;
        }

        $output->writeln('<error>'.$message.'</error>');
    }
}
