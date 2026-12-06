<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\Policy\InterpolationPolicy;

it('interpolates single expression', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('Hello {$inputs.name}!', fn (string $expr) => 'world');
    expect($result)->toBe('Hello world!');
});

it('interpolates multiple expressions from lookup table', function (): void {
    $engine = new Expression();
    $values = ['$inputs.clientId' => 'abc', '$inputs.grantType' => 'authorization_code'];
    $result = $engine->interpolateTemplate(
        'client_id={$inputs.clientId}&grant_type={$inputs.grantType}',
        fn (string $expr) => $values[$expr] ?? '',
    );
    expect($result)->toBe('client_id=abc&grant_type=authorization_code');
});

it('returns string unchanged when no expressions found', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('no expressions here', fn (string $expr) => 'X');
    expect($result)->toBe('no expressions here');
});

it('interpolates ${...} spelling', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('Hello ${inputs.name}!', fn (string $expr) => 'world');
    expect($result)->toBe('Hello world!');
});

it('interpolates mixed spellings', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('Bearer ${inputs.token} and {$inputs.userId}', fn (string $expr) => match ($expr) {
        '$inputs.token' => 'abc1234',
        '$inputs.userId' => '42',
        default => '',
    });
    expect($result)->toBe('Bearer abc1234 and 42');
});

it('converts null and undefined-like to empty string by default', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('Value: {$inputs.missing}', fn (string $expr) => null);
    expect($result)->toBe('Value: ');
});

it('json encodes objects by default', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('{$request.body}', fn (string $expr) => ['id' => 1]);
    expect($result)->toBe('{"id":1}');
});

it('supports custom stringify', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('{$request.body}', fn (string $expr) => ['id' => 1], [
        'stringify' => fn (mixed $value) => json_encode($value, JSON_PRETTY_PRINT),
    ]);
    expect($result)->toBe("{\n    \"id\": 1\n}");
});

it('interpolateTemplate works with InterpolationPolicy object and default fallback', function (): void {
    $engine = new Expression();
    $policy = InterpolationPolicy::default()->withStringify(fn (mixed $v): string => strtoupper((string) $v));
    $result = $engine->interpolateTemplate('Hello {$name}', fn () => 'world', $policy);
    $defaultResult = $engine->interpolateTemplate('Hello {$name}', fn () => 'world');

    expect($result)->toBe('Hello WORLD')
        ->and($defaultResult)->toBe('Hello world');
});

it('json encodes structured values returned by a custom stringify callback', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate('{$request.body}', fn (string $expr) => ['id' => 1], [
        'stringify' => static fn (mixed $value): mixed => $value,
    ]);
    expect($result)->toBe('{"id":1}');
});

it('stringifies booleans as true and false by default', function (): void {
    $engine = new Expression();
    $result = $engine->interpolateTemplate(
        'active={$inputs.active}&enabled={$inputs.enabled}',
        fn (string $expr) => match ($expr) {
            '$inputs.active' => true,
            '$inputs.enabled' => false,
            default => null,
        },
    );

    expect($result)->toBe('active=true&enabled=false');
});
