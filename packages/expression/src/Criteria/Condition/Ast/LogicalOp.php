<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Condition\Ast;

use Alama\Arazzo\Expression\Criteria\Enum\LogicalOperator;
use Alama\Arazzo\Expression\Criteria\Interfaces\ConditionNode;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class LogicalOp implements ConditionNode
{
    public function __construct(
        public LogicalOperator $op,
        public ConditionNode $left,
        public ConditionNode $right,
    ) {}
}
