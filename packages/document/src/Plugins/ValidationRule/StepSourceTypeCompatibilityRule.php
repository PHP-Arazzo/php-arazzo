<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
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
                $target = $s->target;

                // Collect source names referenced by operationId/operationPath.
                $httpSources = $this->httpSources($target);

                // A qualified source reference ($sourceDescriptions.name.op)
                // via operationId/operationPath can only reference OpenAPI
                // sources; asyncapi steps use action/channelPath instead.
                foreach ($httpSources as $srcName) {
                    $source = $doc->sourceDescriptionsCollection()->findSource($srcName);
                    if ($source === null || $source->type !== SourceType::Asyncapi) {
                        continue;
                    }
                    if ($target->action !== null) {
                        // action is set on an asyncapi source: check that the
                        // action type matches the operation's declared action.
                        $this->checkAsyncActionMatch(
                            $doc,
                            $symbols,
                            $srcName,
                            $target->operationId ?? $target->operationPath ?? '',
                            $target->action,
                            $errors,
                            "/workflows/{$wi}/steps/{$si}",
                            $s->stepId,
                        );
                    } else {
                        $errors->error(
                            $this->code(),
                            "Step '{$s->stepId}' references asyncapi source '{$srcName}' via operationId/operationPath; asyncapi steps use action/channelPath instead.",
                            "/workflows/{$wi}/steps/{$si}",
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
                        "/workflows/{$wi}/steps/{$si}/channelPath",
                    );
                }
            }
        }
    }

    /**
     * When an async step references an AsyncAPI operation via operationId
     * (rather than channelPath), the declared action must match the
     * operation's action in the AsyncAPI source (e.g. send vs receive).
     */
    private function checkAsyncActionMatch(
        ArazzoDocument $doc,
        SymbolTable $symbols,
        string $sourceName,
        string $operationRef,
        string $action,
        ErrorCollector $errors,
        string $path,
        string $stepId,
    ): void {
        // Extract the operation name from $sourceDescriptions.name.operationId
        $rest = $operationRef;
        if (str_starts_with($rest, '$sourceDescriptions.')) {
            $rest = substr($rest, strlen('$sourceDescriptions.'));
        }
        $dot = strrpos($rest, '.');
        $operationName = $dot === false ? $rest : substr($rest, $dot + 1);

        $resolution = $symbols->sourceResolutions->get($sourceName);
        if ($resolution === null || $resolution->document === null) {
            return; // Cannot look up operation type without source content
        }

        $content = $resolution->document->content;
        $operations = $content['operations'] ?? null;
        if (!is_array($operations) || !isset($operations[$operationName])) {
            return; // Operation not found in source content
        }

        $opAction = $operations[$operationName]['action'] ?? null;
        if ($opAction === null || $opAction === $action) {
            return; // Action matches or cannot be determined
        }

        $errors->error(
            $this->code(),
            "Step '{$stepId}' declares action '{$action}' but AsyncAPI operation '{$operationName}' is a '{$opAction}' operation.",
            $path,
        );
    }

    /**
     * Extract source names referenced by operationId/operationPath.
     *
     * @return list<string>
     */
    private function httpSources(object $target): array
    {
        $sources = [];
        foreach ([$target->operationId, $target->operationPath] as $ref) {
            if ($ref === null || !str_starts_with($ref, '$sourceDescriptions.')) {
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
