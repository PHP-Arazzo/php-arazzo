<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class StepSourceTypeCompatibilityRule implements ValidationRuleInterface
{
    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        foreach ($doc->workflows as $wi => $w) {
            foreach ($w->steps as $si => $s) {
                $path = "/workflows/{(string)$wi}/steps/{(string)$si}";
                $this->checkStep($s, $path, $doc, $symbols, $errors);
            }
        }
    }

    private function checkStep(
        Step $s,
        string $path,
        ArazzoDocument $doc,
        SymbolTable $symbols,
        ErrorCollector $errors,
    ): void {
        $target = $s->target;

        // Collect source names referenced by operationId/operationPath.
        $httpSources = $this->httpSources($target);

        // A qualified source reference ($sourceDescriptions.name.op)
        // via operationId/operationPath can only reference OpenAPI
        // sources; asyncapi steps use action/channelPath instead.
        foreach ($httpSources as $srcName) {
            $source = $doc->sourceDescriptionsCollection->findSource($srcName);
            if ($source === null || $source->type !== SourceType::Asyncapi) {
                continue;
            }
            if ($target->action !== null) {
                // action is set on an asyncapi source: check that the
                // action type matches the operation's declared action.
                $error = $this->checkAsyncActionMatch(
                    $symbols,
                    $srcName,
                    $target->operationId ?? $target->operationPath ?? '',
                    $target->action,
                    $s->stepId,
                );
                if ($error !== null) {
                    $errors->error($this->code(), $error, $path);
                }
            } else {
                $errors->error(
                    $this->code(),
                    "Step '{$s->stepId}' references asyncapi source '{$srcName}' via operationId/operationPath; asyncapi steps use action/channelPath instead.",
                    $path,
                );
            }
        }

        // channelPath must be a valid runtime expression per the
        // Arazzo runtime-expression ABNF: either `$expression` or
        // `{$expression}` embedded form.
        if ($target->channelPath !== null
            && !str_starts_with($target->channelPath, '$')
            && !str_starts_with($target->channelPath, '{$')) {
            $errors->error(
                $this->code(),
                "Step '{$s->stepId}' field 'channelPath' must be a runtime expression starting with '\$'.",
                "{$path}/channelPath",
            );
        }
    }

    /**
     * When an async step references an AsyncAPI operation via operationId
     * (rather than channelPath), the declared action must match the
     * operation's action in the AsyncAPI source (e.g. send vs receive).
     *
     * @return string|null Error message, or null if no error.
     */
    private function checkAsyncActionMatch(
        SymbolTable $symbols,
        string $sourceName,
        string $operationRef,
        string $action,
        string $stepId,
    ): ?string {
        // Extract the operation name from $sourceDescriptions.name.operationId
        $operationName = $this->extractOperationName($operationRef);

        $resolution = $symbols->sourceResolutions->get($sourceName);
        if ($resolution === null || $resolution->document === null) {
            return null; // Cannot look up operation type without source content
        }

        $opAction = $this->getOperationAction($resolution->document->content, $operationName);
        if ($opAction === null || $opAction === $action) {
            return null; // Action matches or cannot be determined
        }

        return "Step '{$stepId}' declares action '{$action}' but AsyncAPI operation '{$operationName}' is a '{$opAction}' operation.";
    }

    private function extractOperationName(string $operationRef): string
    {
        $rest = $operationRef;
        if (str_starts_with($rest, '$sourceDescriptions.')) {
            $rest = substr($rest, strlen('$sourceDescriptions.'));
        }
        $dot = strrpos($rest, '.');

        return $dot === false ? $rest : substr($rest, $dot + 1);
    }

    private function getOperationAction(array $content, string $operationName): ?string
    {
        $operations = $content['operations'] ?? null;
        if (!is_array($operations) || !isset($operations[$operationName])) {
            return null;
        }

        $opEntry = $operations[$operationName];
        if (!is_array($opEntry)) {
            return null;
        }

        return $opEntry['action'] ?? null;
    }

    /**
     * Extract source names referenced by operationId/operationPath.
     *
     * @param  StepTarget $target
     * @return list<string>
     */
    private function httpSources(StepTarget $target): array
    {
        $sources = [];
        foreach ([$target->operationId, $target->operationPath] as $ref) {
            if ($ref === null || !is_string($ref) || !str_starts_with($ref, '$sourceDescriptions.')) {
                continue;
            }
            $rest = substr($ref, strlen('$sourceDescriptions.'));
            $dot = strpos($rest, '.');
            $srcName = $dot === false ? $rest : substr($rest, 0, $dot);
            if ($srcName !== '' && !in_array($srcName, $sources, true)) {
                $sources[] = $srcName;
            }
        }

        return $sources;
    }

    public function code(): string
    {
        return 'step.source_type_compatibility';
    }
}
