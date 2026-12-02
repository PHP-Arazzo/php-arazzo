<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Registries;

use Alama\Arazzo\Contracts\Attributes\AsSelectorPlugin;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Expression\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;

it('returns isolated per-instance registries from create()', function (): void {
    $instance1 = SelectorPluginRegistry::create();
    $instance2 = SelectorPluginRegistry::create();

    expect($instance1)->not->toBe($instance2);
});

it('pre-populates default plugins on creation', function (): void {
    $registry = SelectorPluginRegistry::create();

    expect($registry->has(ExpressionType::JsonPath))->toBeTrue()
        ->and($registry->has(ExpressionType::JsonPointer))->toBeTrue()
        ->and($registry->has(ExpressionType::XPath))->toBeTrue();
});

it('isolates immutable copies via withPlugin() and snapshot()', function (): void {
    $base = SelectorPluginRegistry::create();
    $customPlugin = new class() implements SelectorPluginInterface
    {
        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::JsonPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return 'custom';
        }

        public function supportedVersions(): array
        {
            return ['custom-1'];
        }
    };

    $derived = $base->withPlugin(ExpressionType::JsonPath, $customPlugin);

    expect($derived)->not->toBe($base)
        ->and($derived->get(ExpressionType::JsonPath))->toBe($customPlugin)
        ->and($base->get(ExpressionType::JsonPath))->not->toBe($customPlugin)
        ->and($base->snapshot())->not->toBe($base);
});

it('registers custom plugins with explicit ExpressionType (last-registered wins)', function (): void {
    $registry = SelectorPluginRegistry::create();
    $customPlugin = new class() implements SelectorPluginInterface
    {
        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::JsonPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return 'custom';
        }

        public function supportedVersions(): array
        {
            return ['custom-1'];
        }
    };

    $registry->register(ExpressionType::JsonPath, $customPlugin);

    expect($registry->get(ExpressionType::JsonPath))->toBe($customPlugin);
});

it('registers plugins via #[AsSelectorPlugin] attribute (last-registered wins)', function (): void {
    $registry = SelectorPluginRegistry::create();

    $attributedPlugin = new #[AsSelectorPlugin(ExpressionType::JsonPath)] class() implements SelectorPluginInterface
    {
        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::JsonPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return 'attributed';
        }

        public function supportedVersions(): array
        {
            return ['attr-1'];
        }
    };

    $registry->register($attributedPlugin);

    expect($registry->get(ExpressionType::JsonPath))->toBe($attributedPlugin);
});
