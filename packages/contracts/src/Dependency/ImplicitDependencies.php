<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Dependency;

use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;

/**
 * @internal stays out of the advertised contract; used internally by the contracts package.
 *
 * Extracts implicit dependencies from runtime expression output references
 * (e.g. {$steps.other.outputs.id}) per the Arazzo 1.1 "Tool Behavior" section:
 * such references create ordering edges exactly like an explicit dependsOn.
 */
final class ImplicitDependencies
{
    private const string OUTPUT_REF_PATTERN = '/\$steps\.([^.\s}\$]+)\.outputs\b/';

    private const string DETAILED_OUTPUT_REF_PATTERN = '/\$steps\.([^.\s}\$,\)]+)\.outputs(?:\.([^.\s}\$,\)]+))?/';

    /**
     * @return list<string> referenced stepIds (deduplicated, self excluded)
     */
    public static function fromStep(Step $step): array
    {
        $ids = [];
        foreach (self::collectFragments($step) as $fragment) {
            foreach (self::extractStepRefs($fragment) as $ref) {
                if ($ref !== $step->stepId) {
                    $ids[$ref] = true;
                }
            }
        }

        /** @var list<string> */
        return array_keys($ids);
    }

    /**
     * Extracts referenced step outputs: list of array{stepId: string, outputKey: ?string}.
     *
     * @return list<array{stepId: string, outputKey: ?string}>
     */
    public static function outputReferencesFromStep(Step $step): array
    {
        $refs = [];
        $seen = [];
        foreach (self::collectFragments($step) as $fragment) {
            foreach (self::extractDetailedRefs($fragment) as $ref) {
                if ($ref['stepId'] !== $step->stepId) {
                    $key = $ref['stepId'].':'.($ref['outputKey'] ?? '');
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $refs[] = $ref;
                    }
                }
            }
        }

        return $refs;
    }

    /**
     * @return list<mixed>
     */
    private static function collectFragments(Step $step): array
    {
        $fragments = [];

        foreach ($step->io->parameters as $parameter) {
            $fragments[] = $parameter->value;
        }

        foreach ($step->io->successCriteria as $criterion) {
            $fragments[] = $criterion->context;
            $fragments[] = $criterion->condition;
        }

        if ($step->target->correlationId !== null) {
            $fragments[] = $step->target->correlationId;
        }

        return [
            ...$fragments,
            ...self::collectRequestBodyFragments($step),
            ...self::collectOutputFragments($step),
        ];
    }

    /**
     * @return list<mixed>
     */
    private static function collectRequestBodyFragments(Step $step): array
    {
        if ($step->io->requestBody === null) {
            return [];
        }

        $fragments = [$step->io->requestBody->payload];
        foreach ($step->io->requestBody->replacements as $replacement) {
            $fragments[] = $replacement->value;
        }

        return $fragments;
    }

    /**
     * @return list<Expression|Selector>
     */
    private static function collectOutputFragments(Step $step): array
    {
        $fragments = [];
        foreach ($step->io->outputs as $expression) {
            if ($expression instanceof Expression || $expression instanceof Selector) {
                $fragments[] = $expression;
            }
        }

        return $fragments;
    }

    /**
     * @return list<string>
     */
    private static function extractStepRefs(mixed $node): array
    {
        if ($node instanceof Expression) {
            return self::matchRefs($node->raw);
        }

        if ($node instanceof Selector) {
            return self::matchRefs($node->context ?? '');
        }

        if (is_string($node)) {
            return self::matchRefs($node);
        }

        if (is_array($node)) {
            $refs = [];
            foreach ($node as $value) {
                foreach (self::extractStepRefs($value) as $ref) {
                    $refs[] = $ref;
                }
            }

            return $refs;
        }

        return [];
    }

    /** @return list<string> */
    private static function matchRefs(string $text): array
    {
        if ($text === '' || !str_contains($text, '$steps.')) {
            return [];
        }

        if (preg_match_all(self::OUTPUT_REF_PATTERN, $text, $m) === 0) {
            return [];
        }

        // '$steps.previous' is a relative runtime reference (previous step in
        // execution order), not a concrete stepId. Skip it here so it isn't
        // treated as an unresolvable dependency.
        return array_values(array_filter(
            $m[1],
            fn (string $id): bool => $id !== 'previous',
        ));
    }

    /**
     * @return list<array{stepId: string, outputKey: ?string}>
     */
    private static function extractDetailedRefs(mixed $node): array
    {
        if ($node instanceof Expression) {
            return self::matchDetailedRefs($node->raw);
        }

        if ($node instanceof Selector) {
            return self::matchDetailedRefs($node->context ?? '');
        }

        if (is_string($node)) {
            return self::matchDetailedRefs($node);
        }

        if (is_array($node)) {
            $refs = [];
            foreach ($node as $value) {
                foreach (self::extractDetailedRefs($value) as $ref) {
                    $refs[] = $ref;
                }
            }

            return $refs;
        }

        return [];
    }

    /**
     * @return list<array{stepId: string, outputKey: ?string}>
     */
    private static function matchDetailedRefs(string $text): array
    {
        if ($text === '' || !str_contains($text, '$steps.')) {
            return [];
        }

        if (preg_match_all(self::DETAILED_OUTPUT_REF_PATTERN, $text, $m, PREG_SET_ORDER) === 0) {
            return [];
        }

        $refs = [];
        foreach ($m as $match) {
            $stepId = $match[1];
            // '$steps.previous' is a relative runtime reference, skip it.
            if ($stepId === 'previous') {
                continue;
            }
            $refs[] = [
                'stepId' => $stepId,
                'outputKey' => $match[2] ?? null,
            ];
        }

        return $refs;
    }
}
