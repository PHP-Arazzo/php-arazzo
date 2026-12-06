<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression;

use Alama\Arazzo\Expression\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Expression\Internal\ScalarStringifier;
use Alama\Arazzo\Expression\Policy\InterpolationPolicy;

/**
 * @internal stays out of the advertised contract; consumed by the Expression facade.
 */
final class Interpolator
{
    private const EXPRESSION_PATTERN = '/\{\$([^}]+)\}|\$\{([^}]+)\}/';

    /**
     * @return list<string>
     */
    public function extract(string $template): array
    {
        $expressions = [];
        preg_match_all(self::EXPRESSION_PATTERN, $template, $fullMatches, PREG_SET_ORDER);

        if (empty($fullMatches)) {
            return [];
        }

        foreach ($fullMatches as $match) {
            $inner = $this->extractInner($match);
            if ($inner === null) {
                continue;
            }

            $trimmed = trim($inner);
            if ($trimmed === '') {
                continue;
            }

            $bare = str_starts_with($trimmed, '$') ? $trimmed : '$'.$trimmed;
            $expressions[] = $bare;
        }

        return $expressions;
    }

    /**
     * @param  array{0: string, 1?: string, 2?: string}  $match
     */
    private function extractInner(array $match): ?string
    {
        if (!empty($match[1])) {
            return $match[1];
        }
        if (!empty($match[2])) {
            return $match[2];
        }

        return null;
    }

    /**
     * @param  callable(string): mixed  $resolver
     * @param  array{stringify?: (callable(mixed): string)|null}  $options
     */
    public function interpolate(string $template, callable $resolver, array $options = []): string
    {
        $policy = new InterpolationPolicy(
            stringify: $options['stringify'] ?? null,
        );

        return $this->interpolateWithPolicy($template, $resolver, $policy);
    }

    public function interpolateWithPolicy(string $template, callable $resolver, ?InterpolationPolicy $policy = null): string
    {
        $effective = $policy ?? InterpolationPolicy::default();
        $stringifyOpt = $effective->getStringify();

        $result = preg_replace_callback(
            self::EXPRESSION_PATTERN,
            function (array $match) use ($resolver, $stringifyOpt): string {
                return $this->processMatch($match, $resolver, $stringifyOpt);
            },
            $template,
        );

        return $result ?? $template;
    }

    /**
     * @param  array{0: string, 1?: string, 2?: string}  $match
     */
    private function processMatch(array $match, callable $resolver, ?callable $stringifyOpt): string
    {
        $inner = $this->extractInner($match);

        if ($inner === null) {
            throw ExpressionSyntaxException::malformedEmbedded();
        }

        $trimmed = trim($inner);
        if ($trimmed === '') {
            throw ExpressionSyntaxException::malformedEmbedded();
        }

        $bare = str_starts_with($trimmed, '$') ? $trimmed : '$'.$trimmed;

        $resolved = $resolver($bare);

        if ($stringifyOpt !== null) {
            return self::stringify(call_user_func($stringifyOpt, $resolved));
        }

        return self::stringify($resolved);
    }

    /**
     * Total stringification: scalars stringify natively, structured values as
     * JSON, everything else (null, and resource handles the resolver cannot
     * produce) as empty. A custom stringifier that returns a non-string is
     * normalised the same way rather than being cast blindly.
     */
    private static function stringify(mixed $value): string
    {
        if (is_scalar($value)) {
            return ScalarStringifier::stringify($value);
        }

        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value);

            return $encoded === false ? '' : $encoded;
        }

        return '';
    }

    public function test(string $raw): bool
    {
        try {
            (new Parser())->parse($raw);

            return true;
        } catch (\Exception) {
            return false;
        }
    }
}
