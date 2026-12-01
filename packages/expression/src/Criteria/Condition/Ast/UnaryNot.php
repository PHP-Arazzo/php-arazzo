<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Condition\Ast;

use Alama\Arazzo\Expression\Criteria\Interfaces\ConditionNode;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class UnaryNot implements ConditionNode
{
    public function __construct(
        public ConditionNode $operand,
    ) {}
}
