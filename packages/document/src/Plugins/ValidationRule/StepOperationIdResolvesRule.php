<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * Resolves an operationId against the operations actually declared in its
 * referenced source description.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class StepOperationIdResolvesRule implements ValidationRuleInterface
{
    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        $singleNonArazoSource = $this->singleNonArazoSource($doc);

        foreach ($doc->workflows as $wi => $w) {
            foreach ($w->steps as $si => $s) {
                $path = "/workflows/{$wi}/steps/{$si}/operationId";
                $this->checkStep($s, $singleNonArazoSource, $symbols, $errors, $path);
            }
        }
    }

    private function checkStep(
        Step $s,
        ?string $singleNonArazoSource,
        SymbolTable $symbols,
        ErrorCollector $errors,
        string $path,
    ): void {
        $operationId = $s->target->operationId;
        if ($operationId === null) {
            return;
        }

        [$sourceName, $operation] = $this->parse($operationId, $singleNonArazoSource);

        if ($sourceName === null) {
            // Cannot determine a source; qualification gate is handled
            // by StepOperationIdSourceScopedRule.
            return;
        }

        if (!$this->sourceExists($symbols, $sourceName)) {
            // Source names are case-insensitive per Arazzo spec;
            // fall back to a case-insensitive lookup.
            $matched = $this->findCaseInsensitiveSource($symbols, $sourceName);
            if ($matched === null) {
                $errors->error(
                    $this->code(),
                    "Step '{$s->stepId}' uses unknown source qualifier '{$sourceName}' in operationId '{$operationId}'.",
                    $path,
                );

                return;
            }
            $sourceName = $matched;
        }

        if (!$symbols->knownOperations->covers($sourceName)) {
            // No resolved operations available (unreachable/skipped
            // source per ADR-005): skip the existence check.
            return;
        }

        if (!$symbols->knownOperations->has($sourceName, $operation)) {
            $errors->error(
                $this->code(),
                "Step '{$s->stepId}' uses unresolved operationId '{$operationId}'.",
                $path,
            );
        }
    }

    /**
     * @return array{0:?string,1:string}
     */
    private function parse(string $operationId, ?string $singleNonArazoSource): array
    {
        $candidate = $operationId;
        if (str_starts_with($candidate, '$sourceDescriptions.')) {
            $candidate = substr($candidate, strlen('$sourceDescriptions.'));
        }

        if (str_contains($candidate, '.')) {
            $parts = explode('.', $candidate, 2);

            return [$parts[0], $parts[1]];
        }

        // Unqualified: only meaningful when a single non-arazo source exists.
        return [$singleNonArazoSource, $operationId];
    }

    private function sourceExists(SymbolTable $symbols, string $sourceName): bool
    {
        return isset($symbols->sourceDescriptions[$sourceName]);
    }

    private function findCaseInsensitiveSource(SymbolTable $symbols, string $sourceName): ?string
    {
        foreach (array_keys($symbols->sourceDescriptions) as $declaredName) {
            if (strtolower($declaredName) === strtolower($sourceName)) {
                return $declaredName;
            }
        }

        return null;
    }

    private function singleNonArazoSource(ArazzoDocument $doc): ?string
    {
        $sources = $doc->nonArazzoSources();

        return count($sources) === 1 ? $sources[0]->name : null;
    }

    public function code(): string
    {
        return 'step.operationid_resolves';
    }
}
