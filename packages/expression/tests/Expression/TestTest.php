<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Expression\Expression;

it('validates correct expressions', function (): void {
    $engine = Expression::create();
    expect($engine->test('$request.header.accept'))->toBeTrue();
    expect($engine->test('{$request.header.accept}'))->toBeTrue();
    expect($engine->test('${request.header.accept}'))->toBeTrue();
});

it('rejects invalid expressions', function (): void {
    $engine = Expression::create();
    expect($engine->test('nonsensical string'))->toBeFalse();
    expect($engine->test('foobar'))->toBeFalse();
});
