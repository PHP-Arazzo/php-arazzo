<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Clock\SystemClock;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\HttpClientInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationResolverInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Observability\NullTracer;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\NullEventDispatcher;
use Alama\Arazzo\Contracts\Support\Http\PsrHttpClient;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\NullLogger;

it('builds immutable TransportContext from a PSR-18 client and supports withers', function (): void {
    $psrClient = Mockery::mock(ClientInterface::class);
    $requestFactory = Mockery::mock(RequestFactoryInterface::class, StreamFactoryInterface::class);
    $customHttp = Mockery::mock(HttpClientInterface::class);
    $correlations = Mockery::mock(PendingCorrelationRegistryInterface::class);

    $base = TransportContext::fromPsrClient($psrClient, $requestFactory);
    $withCorrelations = $base->withCorrelations($correlations);
    $withCustomHttp = $withCorrelations->withHttpClient($customHttp);

    expect($base->psrClient)->toBe($psrClient)
        ->and($base->requestFactory)->toBe($requestFactory)
        ->and($base->httpClient)->toBeInstanceOf(PsrHttpClient::class)
        ->and($base->correlations)->toBeNull()
        ->and($withCorrelations->correlations)->toBe($correlations)
        ->and($withCustomHttp->httpClient)->toBe($customHttp);
});

it('builds immutable ObservabilityContext with fluent withers', function (): void {
    $logger = new NullLogger();
    $tracer = new NullTracer();
    $dispatcher = new NullEventDispatcher();
    $clock = new SystemClock();

    $empty = ObservabilityContext::create();
    $full = $empty
        ->withLogger($logger)
        ->withTracer($tracer)
        ->withEventDispatcher($dispatcher)
        ->withClock($clock);

    expect($empty->logger)->toBeNull()
        ->and($empty->tracer)->toBeNull()
        ->and($empty->dispatcher)->toBeNull()
        ->and($empty->clock)->toBeNull()
        ->and($full->logger)->toBe($logger)
        ->and($full->tracer)->toBe($tracer)
        ->and($full->dispatcher)->toBe($dispatcher)
        ->and($full->clock)->toBe($clock);
});

it('accumulates executors and resolvers immutably on ProtocolBindings and constructs AsProtocolPlugin', function (): void {
    $executor = Mockery::mock(OperationExecutorPluginInterface::class);
    $resolver = Mockery::mock(OperationResolverInterface::class);
    $attr = new AsProtocolPlugin(OperationProtocol::Http);

    $empty = new ProtocolBindings();
    $populated = $empty->withExecutor($executor)->withResolver($resolver);

    expect($empty->executors)->toBe([])
        ->and($empty->resolvers)->toBe([])
        ->and($populated->executors)->toBe([$executor])
        ->and($populated->resolvers)->toBe([$resolver])
        ->and($attr->protocol)->toBe(OperationProtocol::Http);
});
