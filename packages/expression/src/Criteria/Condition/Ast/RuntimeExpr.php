<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Condition\Ast;

use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Expression\Criteria\Interfaces\ConditionNode;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class RuntimeExpr implements ConditionNode
{
    /**
     * @param  list<Accessor>  $accessors
     */
    public function __construct(
        public Expression $expression,
        public string $raw,
        public array $accessors = [],
    ) {}
}
