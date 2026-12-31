<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Preflight;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\Severity;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Throwable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class Preflight
{
    /**
     * @param  list<string>  $supportedXPath
     */
    public function __construct(
        private OperationExecutorRegistry $executors,
        private array $supportedXPath = ['xpath-10'],
    ) {}

    public function validate(ArazzoDocument $document): ValidationResult
    {
        return $this->validateWorkflows($document, $document->workflows);
    }

    public function validateWorkflow(ArazzoDocument $document, Workflow $workflow): ValidationResult
    {
        return $this->validateWorkflows($document, WorkflowReachability::collect($document, $workflow));
    }

    /**
     * @param  iterable<Workflow>  $workflows
     */
    private function validateWorkflows(ArazzoDocument $document, iterable $workflows): ValidationResult
    {
        $errors = [];

        foreach ($workflows as $workflow) {
            foreach ($workflow->steps as $step) {
                $this->checkStep($document, $workflow, $step, $errors);
            }
        }

        return new ValidationResult($document, $errors, []);
    }

    /**
     * @param  list<Error>  $errors
     */
    private function checkStep(ArazzoDocument $document, Workflow $workflow, Step $step, array &$errors): void
    {
        $base = '/workflows/'.$workflow->workflowId.'/steps/'.$step->stepId;

        if ($step->target->hasTarget()) {
            $executor = $this->executors->resolve($step, $document);
            if ($executor === null) {
                $errors[] = new Error(
                    'preflight.no_executor',
                    "No registered operation executor supports step '{$step->stepId}'.",
                    $base,
                    severity: Severity::Error,
                );

                return;
            }

            try {
                $executor->preflight($step, $document);
            } catch (Throwable $e) {
                $errors[] = new Error(
                    'preflight.operation_unresolvable',
                    "Step '{$step->stepId}' operation resolution failed: {$e->getMessage()}",
                    $base,
                    severity: Severity::Error,
                );

                return;
            }
        }

        foreach ($this->selectorsOf($step) as $selector) {
            $version = $selector->version ?? null;
            if ($version !== null && $selector->type->value === 'xpath' && !in_array($version, $this->supportedXPath, true)) {
                $errors[] = new Error(
                    'preflight.unsupported_selector_version',
                    "Selector requests XPath version '{$version}'; evaluator supports: ".implode(', ', $this->supportedXPath).'.',
                    $base.'/parameters',
                    severity: Severity::Error,
                );
            }
        }
    }

    /** @return list<Selector> */
    private function selectorsOf(Step $step): array
    {
        $selectors = [];
        foreach ($step->io->parameters as $parameter) {
            if ($parameter->value instanceof Selector) {
                $selectors[] = $parameter->value;
            }
        }
        foreach ($step->io->outputs as $value) {
            if ($value instanceof Selector) {
                $selectors[] = $value;
            }
        }

        return $selectors;
    }
}
