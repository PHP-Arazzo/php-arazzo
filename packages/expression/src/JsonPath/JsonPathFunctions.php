<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

/**
 * RFC 9535 §2.4 function extensions (`length`, `count`, `match`, `search`, `value`)
 * and filter sub-query resolution (`@` and `$` queries).
 *
 * @internal stays out of the advertised contract; consumed by PredicateEvaluator.
 */
final class JsonPathFunctions
{
    private readonly IRegexpTranslator $regex;

    public function __construct(
        private readonly SelectorContext $selector,
        ?IRegexpTranslator $regex = null,
    ) {
        $this->regex = $regex ?? new IRegexpTranslator();
    }

    /**
     * Evaluate a filter sub-query (`@` relative or `$` absolute) into its nodelist.
     *
     * @param  array<array-key, mixed>  $query
     * @return list<mixed>
     */
    public function evaluateNodes(array $query, mixed $item, FilterContext $ctx): array
    {
        $root = ($query['root'] ?? '@') === '$' ? $ctx->root : $item;
        /** @var list<array<array-key, mixed>> $steps */
        $steps = $query['steps'] ?? [];

        if ($steps === []) {
            return [$root];
        }

        /** @var list<array<array-key, mixed>> $start */
        $start = [$root];

        return $this->selector->select(
            ['kind' => 'selector', 'steps' => $steps],
            $start,
            '$',
            $ctx->visited,
            $ctx->depth,
        );
    }

    /**
     * Resolve a `ValueType` AST node (`literal`, singular `query`, or `function`).
     *
     * @param  array<array-key, mixed>  $node
     */
    public function resolveValue(array $node, mixed $item, FilterContext $ctx): mixed
    {
        $kind = $node['kind'] ?? '';

        if ($kind === 'literal') {
            return $node['value'] ?? null;
        }

        if ($kind === 'query') {
            return $this->fnValue($this->evaluateNodes($node, $item, $ctx));
        }

        if ($kind === 'function') {
            /** @var string $name */
            $name = $node['name'] ?? '';
            /** @var list<array<array-key, mixed>> $args */
            $args = $node['args'] ?? [];

            return $this->evaluateFunction($name, $args, $item, $ctx);
        }

        return Nothing::value();
    }

    /**
     * @param  list<array<array-key, mixed>>  $args
     */
    public function evaluateFunction(string $name, array $args, mixed $item, FilterContext $ctx): mixed
    {
        return match ($name) {
            'length' => $this->fnLength($this->resolveValue($args[0], $item, $ctx)),
            'count' => count($this->evaluateNodes($args[0], $item, $ctx)),
            'value' => $this->fnValue($this->evaluateNodes($args[0], $item, $ctx)),
            'match' => $this->fnRegex($args, $item, $ctx, true),
            'search' => $this->fnRegex($args, $item, $ctx, false),
            default => Nothing::value(),
        };
    }

    private function fnLength(mixed $value): int|Nothing
    {
        if (is_string($value)) {
            return mb_strlen($value, 'UTF-8');
        }

        if (is_array($value)) {
            return count($value);
        }

        if (is_object($value) && !($value instanceof Nothing)) {
            return count((array) $value);
        }

        return Nothing::value();
    }

    /**
     * @param  list<mixed>  $nodes
     */
    private function fnValue(array $nodes): mixed
    {
        return count($nodes) === 1 ? $nodes[0] : Nothing::value();
    }

    /**
     * @param  list<array<array-key, mixed>>  $args
     */
    private function fnRegex(array $args, mixed $item, FilterContext $ctx, bool $fullMatch): bool
    {
        $subject = $this->resolveValue($args[0], $item, $ctx);
        $pattern = $this->resolveValue($args[1], $item, $ctx);

        if (!is_string($subject) || !is_string($pattern)) {
            return false;
        }

        return $fullMatch
            ? $this->regex->match($subject, $pattern)
            : $this->regex->search($subject, $pattern);
    }
}
