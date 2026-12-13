<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria;

use Alama\Arazzo\Contracts\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Data\JsonPathBudget;
use Alama\Arazzo\Expression\JsonPath\FilterContext;
use Alama\Arazzo\Expression\JsonPath\Parser;
use Alama\Arazzo\Expression\JsonPath\Tokenizer;

/**
 * Resolves RFC 9535 JSONPath expressions to concrete array paths and mutates
 * every matched leaf (scalar, null, object, or array) in place.
 *
 * @internal stays out of the advertised contract; consumed by PayloadReplacer.
 */
final class JsonPathMutator
{
    private JsonPathStepMatcher $matcher;

    public function __construct(
        private JsonPathBudget $budget = new JsonPathBudget(),
    ) {
        $this->matcher = new JsonPathStepMatcher($this->budget);
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    public function replace(array &$body, string $expression, mixed $value): void
    {
        if (strlen($expression) > $this->budget->maxExpressionLength) {
            throw SelectorEvaluationException::jsonPathBudgetExceeded('expressionLength');
        }

        $ast = (new Parser((new Tokenizer())->tokenize($expression)))->parse();
        $paths = $this->resolvePaths($ast['steps'], $body);

        foreach ($paths as $path) {
            self::writeAtPath($body, $path, $value);
        }
    }

    /**
     * @param  list<array<array-key, mixed>>  $steps
     * @param  array<array-key, mixed>  $root
     * @return list<list<array-key>>
     */
    private function resolvePaths(array $steps, array $root): array
    {
        /** @var list<array{node: mixed, path: list<array-key>}> $entries */
        $entries = [['node' => $root, 'path' => []]];
        $depth = 0;
        $visited = 0;

        foreach ($steps as $step) {
            $depth++;
            if ($depth > $this->budget->maxSelectorDepth) {
                throw SelectorEvaluationException::jsonPathBudgetExceeded('selectorDepth');
            }

            $ctx = new FilterContext($root, $visited, $depth);
            $entries = $this->advanceStep($step, $entries, $ctx);
            $visited = $ctx->visited;
        }

        if (count($entries) > $this->budget->maxResultSetSize) {
            throw SelectorEvaluationException::jsonPathBudgetExceeded('resultSetSize');
        }

        return array_map(static fn (array $entry): array => $entry['path'], $entries);
    }

    /**
     * @param  array<array-key, mixed>  $step
     * @param  list<array{node: mixed, path: list<array-key>}>  $entries
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private function advanceStep(array $step, array $entries, FilterContext $ctx): array
    {
        $next = [];

        foreach ($entries as $entry) {
            $this->budget->touchNode($ctx->visited);
            $next = array_merge($next, $this->matcher->applyStep($step, $entry, $ctx));
        }

        return $next;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  list<array-key>  $path
     */
    private static function writeAtPath(array &$body, array $path, mixed $value): void
    {
        if ($path === []) {
            if (is_array($value)) {
                $body = $value;
            }

            return;
        }

        $lastIndex = count($path) - 1;
        $current = &$body;

        foreach ($path as $i => $segment) {
            if ($i === $lastIndex) {
                if (array_key_exists($segment, $current)) {
                    $current[$segment] = $value;
                }

                return;
            }

            if (!array_key_exists($segment, $current) || !is_array($current[$segment])) {
                return;
            }

            $current = &$current[$segment];
        }
    }
}
