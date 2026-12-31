<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Composition\ProtocolPolicies;
use Alama\Arazzo\Contracts\Composition\SourceContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Document\Registries\ValidationRuleRegistry;
use Alama\Arazzo\Expression\Criteria\Registries\CriterionEvaluatorRegistry;
use Alama\Arazzo\Expression\Criteria\Registries\ExpressionEvaluatorRegistry;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;
use Alama\Arazzo\Protocol\AsyncApi\AsyncApiProtocol;
use Alama\Arazzo\Protocol\AsyncApi\Plugins\Protocol\AsyncApiProtocolExtension;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Plugins\Protocol\HttpProtocolExtension;
use Alama\Arazzo\Protocol\Rpc\Plugins\Protocol\RpcProtocolExtension;
use Alama\Arazzo\Protocol\Soap\Plugins\Protocol\SoapProtocolExtension;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Sources\Sources;

arch('it will not use debugging functions')
    ->expect(['dd', 'dump', 'ray'])
    ->each->not->toBeUsed();

arch('core does not depend on illuminate framework')
    ->expect('Alama\Arazzo')
    ->not->toUse('Illuminate');

arch('spec dtos are strictly typed and readonly')
    ->expect('Alama\Arazzo\Contracts\Spec')
    ->classes()
    ->toBeReadonly()
    ->toUseStrictTypes();

arch('spec enums live in the Enum namespace')
    ->expect('Alama\Arazzo\Contracts\Spec\Enum')
    ->toBeEnums();

arch('composition DTOs are strictly typed and readonly')
    ->expect('Alama\Arazzo\Contracts\Composition')
    ->classes()
    ->toBeFinal()
    ->toBeReadonly()
    ->ignoring(ProtocolExtensionInterface::class)
    ->toUseStrictTypes();

arch('no package in the monorepo imports PHP-DI')
    ->expect('Alama\Arazzo')
    ->not->toUse('DI');

arch('every protocol extension implements ProtocolExtensionInterface, carries AsProtocolPlugin, and is final readonly')
    ->expect([
        AsyncApiProtocolExtension::class,
        HttpProtocolExtension::class,
        SoapProtocolExtension::class,
        RpcProtocolExtension::class,
    ])
    ->toImplement(ProtocolExtensionInterface::class)
    ->toHaveAttribute(AsProtocolPlugin::class)
    ->toBeFinal()
    ->toBeReadonly();

arch('core composition root does not import concrete protocol packages')
    ->expect([
        Arazzo::class,
        ArazzoFactory::class,
    ])
    ->not->toUse('Alama\Arazzo\Protocol');

it('standardizes public facades, registries, and composition contexts on ::make() rather than ::create()', function (): void {
    $classes = [
        Arazzo::class,
        Document::class,
        Expression::class,
        Sources::class,
        Runner::class,
        AsyncRunner::class,
        AsyncApiProtocol::class,
        HttpProtocol::class,
        OperationExecutorRegistry::class,
        ExpressionEvaluatorRegistry::class,
        CriterionEvaluatorRegistry::class,
        SelectorPluginRegistry::class,
        ValidationRuleRegistry::class,
        ObservabilityContext::class,
        ProtocolPolicies::class,
        ProtocolBindings::class,
        ProtocolContext::class,
        SourceContext::class,
        TransportContext::class,
    ];

    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);
        expect($reflection->hasMethod('create'))
            ->toBeFalse("{$class} must use ::make() instead of ::create()");
    }
});

it('advertises *Interface return contracts on Arazzo static facade accessor @method annotations', function (): void {
    $docComment = (string) (new ReflectionClass(Arazzo::class))->getDocComment();
    preg_match_all('/@method\s+static\s+(\S+)\s+(\w+)\(/', $docComment, $matches, PREG_SET_ORDER);

    expect($matches)->not->toBeEmpty();

    foreach ($matches as [, $returnType, $method]) {
        if (str_starts_with($method, 'with')) {
            expect($returnType)->toBe('ArazzoFactory');

            continue;
        }

        expect(str_ends_with($returnType, 'Interface'))
            ->toBeTrue("Arazzo::{$method}() @method annotation must return an *Interface contract, got {$returnType}");
    }
});
