<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Contracts\Discovery;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Discovery\PluginInstantiator;
use Alama\Arazzo\Contracts\Exceptions\PluginInstantiationException;

final class InstantiatorFixtureService
{
    public function __construct(public readonly string $name) {}
}

#[AsValidationRulePlugin]
final class OptionalMakeServicePlugin
{
    private function __construct(
        public readonly ?InstantiatorFixtureService $service,
        public readonly string $tag,
    ) {}

    public static function make(?InstantiatorFixtureService $service = null, string $tag = 'default'): self
    {
        return new self($service, $tag);
    }
}

#[AsValidationRulePlugin]
final class RequiredMakeServicePlugin
{
    private function __construct(public readonly InstantiatorFixtureService $service) {}

    public static function make(InstantiatorFixtureService $service): self
    {
        return new self($service);
    }
}

#[AsValidationRulePlugin]
final class UnresolvableMakeWithPublicCtorPlugin
{
    public function __construct(public readonly string $origin = 'ctor') {}

    public static function make(string $requiredWithoutDefault): self
    {
        return new self($requiredWithoutDefault);
    }
}

#[AsValidationRulePlugin]
final class UnionAndVariadicMakePlugin
{
    private function __construct(public readonly InstantiatorFixtureService|string $dep) {}

    public static function make(string|InstantiatorFixtureService $dep, string ...$extra): self
    {
        return new self($dep);
    }
}

#[AsValidationRulePlugin]
final class InstanceMakeFallbackPlugin
{
    public function __construct(public readonly string $origin = 'ctor-fallback') {}

    public function make(): self
    {
        return new self('instance-make');
    }
}

#[AsValidationRulePlugin]
abstract class AbstractPluginFixture {}

#[AsValidationRulePlugin]
interface InterfacePluginFixture {}

#[AsValidationRulePlugin]
trait TraitPluginFixture {}

afterEach(function (): void {
    PluginDiscovery::reset();
});

it('forwards matching services to static make() factories with optional parameters', function (): void {
    $service = new InstantiatorFixtureService('injected');

    $withService = PluginInstantiator::instantiate(
        OptionalMakeServicePlugin::class,
        AsValidationRulePlugin::class,
        [$service],
    );
    $withoutService = PluginInstantiator::instantiate(
        OptionalMakeServicePlugin::class,
        AsValidationRulePlugin::class,
    );

    expect($withService)->toBeInstanceOf(OptionalMakeServicePlugin::class)
        ->and($withService->service)->toBe($service)
        ->and($withService->tag)->toBe('default')
        ->and($withoutService)->toBeInstanceOf(OptionalMakeServicePlugin::class)
        ->and($withoutService->service)->toBeNull()
        ->and($withoutService->tag)->toBe('default');
});

it('forwards matching services to static make() factories with required typed parameters', function (): void {
    $service = new InstantiatorFixtureService('required');

    $instance = PluginInstantiator::instantiate(
        RequiredMakeServicePlugin::class,
        AsValidationRulePlugin::class,
        [$service],
    );

    expect($instance)->toBeInstanceOf(RequiredMakeServicePlugin::class)
        ->and($instance->service)->toBe($service);
});

it('falls back to the public constructor when static make() has unresolvable required arguments', function (): void {
    $instance = PluginInstantiator::instantiate(
        UnresolvableMakeWithPublicCtorPlugin::class,
        AsValidationRulePlugin::class,
    );

    expect($instance)->toBeInstanceOf(UnresolvableMakeWithPublicCtorPlugin::class)
        ->and($instance->origin)->toBe('ctor');
});

it('matches union-typed services, tolerates variadic factory params, and ignores non-static make()', function (): void {
    $service = new InstantiatorFixtureService('union');

    $unionInstance = PluginInstantiator::instantiate(
        UnionAndVariadicMakePlugin::class,
        AsValidationRulePlugin::class,
        [$service],
    );
    $fallbackInstance = PluginInstantiator::instantiate(
        InstanceMakeFallbackPlugin::class,
        AsValidationRulePlugin::class,
    );

    expect($unionInstance)->toBeInstanceOf(UnionAndVariadicMakePlugin::class)
        ->and($unionInstance->dep)->toBe($service)
        ->and($fallbackInstance)->toBeInstanceOf(InstanceMakeFallbackPlugin::class)
        ->and($fallbackInstance->origin)->toBe('ctor-fallback');
});

it('rejects abstract classes, interfaces, and traits with a clear domain exception', function (string $class): void {
    /** @var class-string $class */
    expect(fn () => PluginInstantiator::instantiate($class, AsValidationRulePlugin::class))
        ->toThrow(function (PluginInstantiationException $exception): void {
            expect($exception->codeId)->toBe('plugin.abstract_class')
                ->and($exception->getMessage())->toContain('cannot be auto-instantiated');
        });
})->with([
    'abstract class' => [AbstractPluginFixture::class],
    'interface' => [InterfacePluginFixture::class],
    'trait' => [TraitPluginFixture::class],
]);

it('skips abstract classes in PluginDiscovery::classesWith and instantiate', function (): void {
    PluginDiscovery::overrideClasses([
        AbstractPluginFixture::class,
        OptionalMakeServicePlugin::class,
    ]);

    expect(PluginDiscovery::classesWith(AsValidationRulePlugin::class))
        ->toBe([OptionalMakeServicePlugin::class]);

    $instances = PluginDiscovery::instantiate(AsValidationRulePlugin::class);

    expect($instances)->toHaveCount(1)
        ->and($instances[0])->toBeInstanceOf(OptionalMakeServicePlugin::class);
});
