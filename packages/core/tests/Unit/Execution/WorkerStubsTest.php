<?php

declare(strict_types=1);

namespace Tests\Unit\Execution;

use Alama\Arazzo\Expression\ExpressionInterface;
use Alama\Arazzo\Runner\Events\StepExecutedEvent;

it('has interfaces and events', function (): void {
    expect(interface_exists(ExpressionInterface::class))->toBeTrue()
        ->and(class_exists(StepExecutedEvent::class))->toBeTrue();
});
