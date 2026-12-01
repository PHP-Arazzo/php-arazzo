<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Condition\Ast;

use Alama\Arazzo\Expression\Criteria\Interfaces\ConditionNode;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class Literal implements ConditionNode
{
    public function __construct(
        public string|int|float|bool|null $value,
    ) {}
}
