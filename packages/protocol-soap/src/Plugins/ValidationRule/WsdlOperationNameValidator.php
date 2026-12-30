<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class WsdlOperationNameValidator
{
    public static function violation(Step $step, ArazzoDocument $doc, SymbolTable $symbols): ?string
    {
        $raw = $step->target->operationName ?? '';
        $parsed = self::parseOperationName($raw, $doc->specVersion);

        return self::operationNameViolation($step, $parsed, $doc, $symbols);
    }

    /**
     * @return array{source: ?string, operation: ?string, error: ?string}
     */
    private static function parseOperationName(string $operationName, SpecVersion $version): array
    {
        $raw = trim($operationName);
        if ($raw === '') {
            return ['source' => null, 'operation' => null, 'error' => 'empty'];
        }

        $braced = self::matchBracedReference($raw, $version);
        if ($braced !== null) {
            return $braced;
        }

        if (preg_match('/^\$sourceDescriptions\.([A-Za-z0-9_-]+)\.(.+)$/', $raw, $matches) === 1) {
            return ['source' => $matches[1], 'operation' => $matches[2], 'error' => null];
        }

        if (str_starts_with($raw, '$')
            || str_contains($raw, '{')
            || str_contains($raw, '}')
            || str_contains($raw, '#')
        ) {
            return ['source' => null, 'operation' => null, 'error' => 'malformed'];
        }

        return ['source' => null, 'operation' => $raw, 'error' => null];
    }

    /**
     * @return array{source: ?string, operation: ?string, error: ?string}|null
     */
    private static function matchBracedReference(string $operationName, SpecVersion $version): ?array
    {
        $patterns = $version === SpecVersion::V1_0
            ? [
                '/^\{\$sourceDescriptions\.([A-Za-z0-9_-]+)\.url\}#(.+)$/',
                '/^\$\{sourceDescriptions\.([A-Za-z0-9_-]+)\.url\}#(.+)$/',
            ]
            : ['/^\{\$sourceDescriptions\.([A-Za-z0-9_-]+)\.url\}#(.+)$/'];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $operationName, $matches) === 1) {
                return ['source' => $matches[1], 'operation' => $matches[2], 'error' => null];
            }
        }

        return null;
    }

    /**
     * @param  array{source: ?string, operation: ?string, error: ?string}  $parsed
     */
    private static function operationNameViolation(
        Step $step,
        array $parsed,
        ArazzoDocument $doc,
        SymbolTable $symbols,
    ): ?string {
        if ($parsed['error'] !== null) {
            return self::syntaxViolation($step, $parsed['error']);
        }

        if ($parsed['source'] !== null) {
            return self::qualifiedViolation($step, $parsed, $doc, $symbols);
        }

        return self::plainViolation($step, $parsed, $doc, $symbols);
    }

    private static function syntaxViolation(Step $step, string $error): string
    {
        if ($error === 'empty') {
            return "Step '{$step->stepId}' has an empty operationName.";
        }

        return "Step '{$step->stepId}' has a malformed operationName '{$step->target->operationName}'.";
    }

    /**
     * @param  array{source: ?string, operation: ?string, error: ?string}  $parsed
     */
    private static function qualifiedViolation(
        Step $step,
        array $parsed,
        ArazzoDocument $doc,
        SymbolTable $symbols,
    ): ?string {
        $sourceName = $parsed['source'] ?? '';
        $source = $doc->findSource($sourceName);
        if ($source === null) {
            return "Step '{$step->stepId}' references unknown source '{$sourceName}' in operationName.";
        }

        if (!$source->isWsdl()) {
            return self::nonWsdlViolation($step, $source);
        }

        return self::unresolvedOperationViolation($step, $source, $parsed, $symbols);
    }

    /**
     * @param  array{source: ?string, operation: ?string, error: ?string}  $parsed
     */
    private static function plainViolation(Step $step, array $parsed, ArazzoDocument $doc, SymbolTable $symbols): ?string
    {
        $nonArazzo = $doc->nonArazzoSources();
        if ($nonArazzo === []) {
            return "Step '{$step->stepId}' uses operationName (wsdl) but the document has no wsdl source.";
        }

        if (count($nonArazzo) !== 1) {
            return "Step '{$step->stepId}' has ambiguous plain operationName '{$step->target->operationName}' across multiple sources; qualify it with a source name.";
        }

        $source = $nonArazzo[0];
        if (!$source->isWsdl()) {
            return self::nonWsdlViolation($step, $source);
        }

        return self::unresolvedOperationViolation($step, $source, $parsed, $symbols);
    }

    private static function nonWsdlViolation(Step $step, SourceDescription $source): string
    {
        return "Step '{$step->stepId}' uses operationName (wsdl) but references source '{$source->name}' of type ".($source->type === null ? 'unknown' : $source->type->value).'. wsdl steps require a wsdl source.';
    }

    /**
     * @param  array{source: ?string, operation: ?string, error: ?string}  $parsed
     */
    private static function unresolvedOperationViolation(
        Step $step,
        SourceDescription $source,
        array $parsed,
        SymbolTable $symbols,
    ): ?string {
        if (!$symbols->knownOperations->covers($source->name)) {
            return null;
        }

        $raw = $step->target->operationName ?? '';
        $normalized = $parsed['operation'] ?? '';
        if (self::isKnownOperation($symbols, $source->name, $raw, $normalized)) {
            return null;
        }

        return "Step '{$step->stepId}' uses unresolved operationName '{$raw}' in wsdl source '{$source->name}'.";
    }

    private static function isKnownOperation(SymbolTable $symbols, string $sourceName, string $operationName, string $normalized): bool
    {
        $candidates = [
            $operationName,
            $normalized,
            '$sourceDescriptions.'.$sourceName.'.'.$normalized,
            '{$sourceDescriptions.'.$sourceName.'.url}#'.$normalized,
            '${sourceDescriptions.'.$sourceName.'.url}#'.$normalized,
        ];

        foreach (array_unique($candidates) as $candidate) {
            if ($symbols->knownOperations->has($sourceName, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
