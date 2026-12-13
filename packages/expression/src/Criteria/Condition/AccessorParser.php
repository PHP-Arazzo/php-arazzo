<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Condition;

use Alama\Arazzo\Contracts\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Expression\Criteria\Condition\Ast\Accessor;
use Alama\Arazzo\Expression\Criteria\Condition\Ast\Index;
use Alama\Arazzo\Expression\Criteria\Condition\Ast\Member;
use Alama\Arazzo\Expression\Parser as ExpressionParser;

/**
 * Splits a captured simple-condition runtime-expression operand into the
 * longest valid runtime-expression prefix and its trailing accessor chain.
 *
 * The runtime-expression grammar has no accessor syntax, while the Criterion
 * Object Operators table allows `[]` index and `.` property de-reference on a
 * runtime-expression operand. The expression parser remains the authority on
 * what a valid base is.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class AccessorParser
{
    private ExpressionParser $expressionParser;

    public function __construct()
    {
        $this->expressionParser = new ExpressionParser();
    }

    /**
     * @return array{string, list<Accessor>}
     */
    public function split(string $captured): array
    {
        [$bare, $trailing, $braced] = self::splitBraced($captured);
        [$base, $accessors] = $this->splitBare($bare, $captured, $braced);

        if ($trailing !== null) {
            return [$base, [...$accessors, ...$this->parseAccessors($trailing)]];
        }

        return [$base, $accessors];
    }

    /**
     * @return array{string, list<Accessor>}
     */
    private function splitBare(string $bare, string $captured, bool $braced): array
    {
        $maxCut = self::bareMaxCut($bare, $braced);

        $cuts = [];
        for ($i = 1; $i < $maxCut; $i++) {
            if ($bare[$i] === '.' || $bare[$i] === '[') {
                $cuts[] = $i;
            }
        }
        $cuts[] = $maxCut;

        foreach (array_reverse($cuts) as $cut) {
            $prefix = substr($bare, 0, $cut);
            if ($prefix === '' || !str_starts_with($prefix, '$') || !$this->isExpression($prefix)) {
                continue;
            }

            return [$prefix, $this->parseAccessors(substr($bare, $cut))];
        }

        throw ConditionSyntaxException::malformedRuntimeExpr($captured);
    }

    /**
     * For unbraced JSON-pointer operands in simple conditions (e.g.
     * `$response.body#/items/0.id`), stop the pointer before trailing `.` or
     * `[` accessors on the final segment; explicitly braced expressions
     * (`{$response.body#/user.name}`) keep dotted pointer segments intact.
     */
    private static function bareMaxCut(string $bare, bool $braced): int
    {
        $length = strlen($bare);
        if ($braced) {
            return $length;
        }

        $hashPos = strpos($bare, '#');
        if ($hashPos === false) {
            return $length;
        }

        $lastSlash = strrpos($bare, '/');
        $start = ($lastSlash !== false && $lastSlash > $hashPos) ? $lastSlash + 1 : $hashPos + 1;
        for ($i = $start; $i < $length; $i++) {
            if ($bare[$i] === '.' || $bare[$i] === '[') {
                return $i;
            }
        }

        return $length;
    }

    private function isExpression(string $candidate): bool
    {
        try {
            $this->expressionParser->parse($candidate);

            return true;
        } catch (ExpressionSyntaxException) {
            return false;
        }
    }

    /**
     * @return list<Accessor>
     */
    private function parseAccessors(string $rest): array
    {
        $accessors = [];
        $length = strlen($rest);
        $i = 0;

        while ($i < $length) {
            $remaining = substr($rest, $i);

            if ($rest[$i] === '.' && preg_match('/^\.([A-Za-z0-9_\-~%@+:]+)/', $remaining, $m) === 1) {
                $accessors[] = new Member($m[1]);
                $i += strlen($m[0]);

                continue;
            }

            if ($rest[$i] === '[' && preg_match('/^\[(\d+)\]/', $remaining, $m) === 1) {
                $accessors[] = new Index((int) $m[1]);
                $i += strlen($m[0]);

                continue;
            }

            throw ConditionSyntaxException::malformedAccessor($rest);
        }

        return $accessors;
    }

    /**
     * Separate a braced runtime expression (`{$...}` or `${...}`) from any
     * trailing accessor chain written after the closing brace, preserving the
     * explicit `}` boundary.
     *
     * @return array{string, ?string, bool}
     */
    private static function splitBraced(string $captured): array
    {
        $isAlt = str_starts_with($captured, '${');
        if ($isAlt || str_starts_with($captured, '{')) {
            $closing = strpos($captured, '}');
            if ($closing !== false) {
                $prefixLen = $isAlt ? 2 : 1;
                $inner = trim(substr($captured, $prefixLen, $closing - $prefixLen));
                if ($inner === '' || ($isAlt === str_starts_with($inner, '$'))) {
                    throw ConditionSyntaxException::malformedRuntimeExpr($captured);
                }

                $bare = $isAlt ? '$'.$inner : $inner;
                $rest = substr($captured, $closing + 1);

                return [$bare, $rest === '' ? null : $rest, true];
            }
        }

        return [$captured, null, false];
    }
}
