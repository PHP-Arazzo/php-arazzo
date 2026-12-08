<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class StepAsyncSourceReferenceRule implements ValidationRuleInterface
{
    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        foreach ($doc->workflows as $wi => $w) {
            foreach ($w->steps as $si => $s) {
                $target = $s->target;

                foreach ($this->httpSources($target) as $srcName) {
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
            }
        }
    }

    /**
     * @return list<string>
     */
    private function httpSources(StepTarget $target): array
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
        return 'step.async_source_reference';
    }
}
