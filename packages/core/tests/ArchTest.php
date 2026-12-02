<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoCoreFactory;
use Alama\Arazzo\ArazzoRunnerBuilder;
use Alama\Arazzo\ArazzoRuntime;
use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Protocol\Http\Plugins\Protocol\HttpProtocolExtension;
use Alama\Arazzo\Protocol\Rpc\Plugins\Protocol\RpcProtocolExtension;
use Alama\Arazzo\Protocol\Soap\Plugins\Protocol\SoapProtocolExtension;
use Alama\Arazzo\ProtocolExtensionDiscovery;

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
        ArazzoRuntime::class,
        ArazzoCoreFactory::class,
        ArazzoRunnerBuilder::class,
        ProtocolExtensionDiscovery::class,
    ])
    ->not->toUse('Alama\Arazzo\Protocol');
