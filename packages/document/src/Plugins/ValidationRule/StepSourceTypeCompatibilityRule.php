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
                        continue; // operationId is a selector within an async action
                    }
                    $errors->error(
                        $this->code(),
                        "Step '{$s->stepId}' references asyncapi source '{$srcName}' via operationId/operationPath; asyncapi steps use action/channelPath instead.",
                        "/workflows/{$wi}/steps/{$si}",
                    );
                }

                // An OpenAPI source must not be referenced via operationId/operationPath
                // while the step also declares async action/channelPath.
                $hasHttpTarget = $target->operationId !== null || $target->operationPath !== null;
                $hasAsyncTarget = $target->action !== null || $target->channelPath !== null;
                if ($hasHttpTarget && $hasAsyncTarget) {
                    foreach ($httpSources as $srcName) {
                        $source = $doc->sourceDescriptionsCollection()->findSource($srcName);
                        if ($source !== null && $source->type === SourceType::Openapi) {
                            $errors->error(
                                $this->code(),
                                "Step '{$s->stepId}' mixes openapi operationId/operationPath with async action/channelPath on source '{$srcName}'.",
                                "/workflows/{$wi}/steps/{$si}",
                            );
                            break;
                        }
                    }
                }
            }
        }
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
