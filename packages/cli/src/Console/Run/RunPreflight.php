<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Runner\Preflight\StepPreflightValidator;

/**
 * Loads an Arazzo document and runs preflight workflow, input, and dependency checks
 * for `arazzo run` before any network request is dispatched.
 *
 * @internal
 */
final readonly class RunPreflight
{
    public function __construct(
        private RunOutputEmitter $emitter = new RunOutputEmitter(),
        private UnixProcessControl $processControl = new UnixProcessControl(),
    ) {}

    /**
     * Temporarily switches to the document's parent directory so protocol
     * resolvers can load relative `sourceDescriptions[*].url` paths, masking
     * Unix termination signals while restoring the previous directory.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function inDocumentDirectory(string $file, callable $callback): mixed
    {
        $previousCwd = getcwd();
        $docDir = dirname($file);
        $switched = $previousCwd !== false && $docDir !== '' && $docDir !== '.' && is_dir($docDir) && chdir($docDir);

        try {
            return $callback();
        } finally {
            if ($switched) {
                $this->processControl->withMaskedSignals(static fn () => chdir($previousCwd));
            }
        }
    }

    public function load(DocumentInterface $facade, RunExecutionContext $ctx): ?ArazzoDocument
    {
        try {
            return $facade->load($ctx->file());
        } catch (ArazzoException $e) {
            $code = $e->codeId !== '' ? $e->codeId : 'document.parse_error';
            $this->emitter->emitErrors($ctx, '', [['code' => $code, 'message' => $e->getMessage(), 'path' => $e->path]], 'PARSE ERROR');

            return null;
        }
    }

    public function resolveWorkflow(ArazzoDocument $document, RunExecutionContext $ctx): ?Workflow
    {
        $stepId = $ctx->stepId();
        $workflowId = $ctx->workflowId();

        if ($stepId !== null) {
            try {
                return (new StepPreflightValidator())->resolveTargetWorkflow($document, $stepId, $workflowId);
            } catch (ArazzoException $e) {
                $code = $e->codeId !== '' ? $e->codeId : 'runner.unknown_step';
                $this->emitter->emitErrors($ctx, $workflowId ?? '', [['code' => $code, 'message' => $e->getMessage(), 'path' => $e->path]]);

                return null;
            }
        }

        $workflow = $workflowId !== null
            ? $document->findWorkflow($workflowId)
            : $document->firstWorkflow();

        if ($workflow === null) {
            $msg = sprintf("unknown workflow '%s'", (string) $workflowId);
            $this->emitter->emitErrors($ctx, (string) $workflowId, [['code' => 'runner.unknown_workflow', 'message' => $msg, 'path' => '']]);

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
        /** @var string|null $rawInput */
        $rawInput = $ctx->input->getOption('input');
        $workflowId = (string) $workflow->workflowId;
        $inputs = $this->parseInputs($rawInput, $ctx, $workflowId);
        if ($inputs === null) {
            return null;
        }

        $preflightResult = $facade->validateInputs($doc, $workflowId, $inputs);
        if (!$preflightResult->isValid()) {
            $this->emitValidationErrors($ctx, $preflightResult->errors, $workflowId);

            return null;
        }

        $inputs = $preflightResult->inputs;
        $stepId = $ctx->stepId();

        if ($stepId !== null && $ctx->noDeps()) {
            /** @var list<Error> $depErrors */
            $depErrors = [];
            (new StepPreflightValidator())->validateStepDependencies($doc, $stepId, $workflowId, $inputs, $depErrors);
            if ($depErrors !== []) {
                $this->emitValidationErrors($ctx, $depErrors, $workflowId, ['Supply the value via --input or remove --no-deps.']);

                return null;
            }
        }

        return $inputs;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseInputs(?string $rawInput, RunExecutionContext $ctx, string $workflowId): ?array
    {
        if (!is_string($rawInput) || $rawInput === '') {
            return [];
        }

        $jsonContent = $this->readInputJson($rawInput, $ctx, $workflowId);
        if ($jsonContent === null) {
            return null;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($jsonContent, true);

        if (!is_array($decoded)) {
            $this->emitter->emitErrors($ctx, $workflowId, [[
                'code' => 'cli.invalid_input',
                'message' => '--input must be a JSON object or @file containing one',
                'path' => '',
            ]]);

            return null;
        }

        return $decoded;
    }

    private function readInputJson(string $rawInput, RunExecutionContext $ctx, string $workflowId): ?string
    {
        if (!str_starts_with($rawInput, '@')) {
            return $rawInput;
        }

        $path = substr($rawInput, 1);
        $contents = ($path !== '' && is_file($path) && is_readable($path)) ? file_get_contents($path) : false;
        if ($contents === false) {
            $this->emitter->emitErrors($ctx, $workflowId, [[
                'code' => 'cli.input_file_unreadable',
                'message' => 'Input file not found or not readable: '.$path,
                'path' => '',
            ]]);

            return null;
        }

        return $contents;
    }

    /**
     * @param  list<Error>  $errors
     * @param  list<string>  $notices
     */
    private function emitValidationErrors(
        RunExecutionContext $ctx,
        array $errors,
        string $workflowId,
        array $notices = [],
    ): void {
        $mapped = array_map(
            static fn (Error $error): array => ['code' => $error->code, 'message' => $error->message, 'path' => $error->path],
            $errors,
        );
        $this->emitter->emitErrors($ctx, $workflowId, $mapped, 'failed', $notices);
    }
}
