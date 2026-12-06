<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Internal;

use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\ExpressionInterface;
use Alama\Arazzo\Expression\Interfaces\SelectorMatchPluginInterface;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;

/**
 * Evaluates criterion match existence against registered selector plugins,
 * falling back to {@see ExpressionInterface::evaluateRawSelector()} when a
 * custom plugin only implements value extraction.
 *
 * @internal stays out of the advertised contract; consumed by criterion evaluators.
 */
final readonly class SelectorMatcher
{
    public function __construct(
        private ExpressionInterface $expression,
    ) {}

    /**
     * @throws SelectorEvaluationException on syntax, budget, or unsupported-version errors
     */
    public function matches(
        ExpressionType $type,
        string $selector,
        mixed $data,
        ?string $version = null,
    ): bool {
        $plugin = SelectorPluginRegistry::create()->get($type);
        if ($plugin instanceof SelectorMatchPluginInterface) {
            return $plugin->matches($data, $selector, $version);
        }

        return self::evaluateFallback(
            $this->expression->evaluateRawSelector($type, $selector, $data, $version),
        );
    }

    public static function evaluateFallback(mixed $result): bool
    {
        if (is_array($result)) {
            return $result !== [];
        }

        if (is_object($result)) {
            return true;
        }

        if (is_bool($result)) {
            return $result;
        }

        if (is_float($result) || is_int($result)) {
            $number = (float) $result;

            return !is_nan($number) && $number != 0.0;
        }

        return is_string($result) && $result !== '';
    }
}
