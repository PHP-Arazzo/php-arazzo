<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Condition;

use Alama\Arazzo\Expression\Criteria\Interfaces\ConditionNode;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
interface ParserInterface
{
    public function parse(string $condition): ConditionNode;
}
