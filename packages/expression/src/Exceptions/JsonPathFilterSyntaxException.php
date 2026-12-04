<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Exceptions;

final class JsonPathFilterSyntaxException extends JsonPathSyntaxException
{
    public static function nonSingularComparison(): self
    {
        return new self('Non-singular query is not allowed in a JSONPath filter comparison', '', 'jsonpath.syntax');
    }

    public static function invalidFunctionArity(string $name, int $expected, int $actual): self
    {
        return new self("JSONPath function '{$name}()' expects {$expected} argument(s), got {$actual}", '', 'jsonpath.syntax');
    }

    public static function invalidArgumentType(string $name, int $position, string $expected): self
    {
        return new self("Argument {$position} of JSONPath function '{$name}()' must be {$expected}", '', 'jsonpath.syntax');
    }

    public static function logicalInComparison(string $name): self
    {
        return new self("LogicalType function '{$name}()' cannot be used in a comparison", '', 'jsonpath.syntax');
    }

    public static function valueAsTestExpr(string $name): self
    {
        return new self("ValueType function '{$name}()' cannot be used directly as a filter test expression", '', 'jsonpath.syntax');
    }

    public static function literalAsTestExpr(): self
    {
        return new self('Literal value cannot be used directly as a JSONPath filter test expression', '', 'jsonpath.syntax');
    }
}
