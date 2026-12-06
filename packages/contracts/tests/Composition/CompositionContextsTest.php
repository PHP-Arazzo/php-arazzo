<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Clock\SystemClock;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolPolicies;
use Alama\Arazzo\Contracts\Composition\SourceContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Observability\NullTracer;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\NullEventDispatcher;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Log\NullLogger;

it('builds immutable TransportContext from a PSR-18 client and supports withers', function (): void {
    $psrClient = Mockery::mock(ClientInterface::class);
    $requestFactory = Mockery::mock(RequestFactoryInterface::class, StreamFactoryInterface::class, UriFactoryInterface::class);
    $customHttp = Mockery::mock(ClientInterface::class);
    $correlations = Mockery::mock(PendingCorrelationRegistryInterface::class);

    $base = TransportContext::fromPsrClient($psrClient, $requestFactory);
    $withCorrelations = $base->withCorrelations($correlations);
    $withCustomHttp = $withCorrelations->withHttpClient($customHttp);

    expect($base->httpClient)->toBe($psrClient)
        ->and($base->requestFactory)->toBe($requestFactory)
        ->and($base->streamFactory)->toBe($requestFactory)
        ->and($base->uriFactory)->toBe($requestFactory)
        ->and($base->correlations)->toBeNull()
        ->and($withCorrelations->correlations)->toBe($correlations)
        ->and($withCustomHttp->httpClient)->toBe($customHttp);
});

it('rejects TransportContext::fromPsrClient when StreamFactoryInterface or UriFactoryInterface is missing', function (): void {
    $client = Mockery::mock(ClientInterface::class);
    $reqOnly = Mockery::mock(RequestFactoryInterface::class);
    $reqAndStream = Mockery::mock(RequestFactoryInterface::class, StreamFactoryInterface::class);

    expect(fn () => TransportContext::fromPsrClient($client, $reqOnly))
        ->toThrow(InvalidArgumentException::class, 'StreamFactoryInterface');
    expect(fn () => TransportContext::fromPsrClient($client, $reqAndStream))
        ->toThrow(InvalidArgumentException::class, 'UriFactoryInterface');
});

it('builds immutable ObservabilityContext with fluent withers', function (): void {
    $logger = new NullLogger();
    $tracer = new NullTracer();
    $dispatcher = new NullEventDispatcher();
    $clock = new SystemClock();

    $empty = ObservabilityContext::make();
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

it('accumulates executors and source normalizers immutably on ProtocolBindings and constructs AsProtocolPlugin', function (): void {
    $executor = Mockery::mock(OperationExecutorPluginInterface::class);
    $normalizer = Mockery::mock(SourceNormalizerInterface::class);
    $attr = new AsProtocolPlugin(OperationProtocol::Http);

    $empty = new ProtocolBindings();
    $populated = $empty->withExecutor($executor)->withSourceNormalizer($normalizer);

    expect($empty->executors)->toBe([])
        ->and($empty->normalizers)->toBe([])
        ->and($populated->executors)->toBe([$executor])
        ->and($populated->normalizers)->toBe([$normalizer])
        ->and($attr->protocol)->toBe(OperationProtocol::Http)
        ->and($attr->key())->toBe('http')
        ->and((new AsProtocolPlugin('graphql'))->key())->toBe('graphql');
});

it('stores and retrieves typed protocol policies immutably on ProtocolPolicies', function (): void {
    $policyA = new stdClass();
    $empty = ProtocolPolicies::empty();
    $withPolicy = $empty->with($policyA);

    expect($empty->get(stdClass::class))->toBeNull()
        ->and($withPolicy->get(stdClass::class))->toBe($policyA)
        ->and($withPolicy->get(DateTimeImmutable::class))->toBeNull();
});

it('builds immutable ProtocolContext carrying SourceContext and ProtocolPolicies', function (): void {
    $expression = Mockery::mock(ExpressionInterface::class);
    $resolver = Mockery::mock(SourceResolverInterface::class);
    $fetcher = Mockery::mock(SourceFetcherInterface::class);
    $sources = new SourceContext($resolver, $fetcher);
    $client = Mockery::mock(ClientInterface::class);
    $factory = Mockery::mock(RequestFactoryInterface::class, StreamFactoryInterface::class, UriFactoryInterface::class);
    $transport = TransportContext::fromPsrClient($client, $factory);
    $observability = ObservabilityContext::make();
    $policy = new stdClass();

    $context = new ProtocolContext($expression, $sources, $transport, $observability);
    $withPolicies = $context->withPolicies(ProtocolPolicies::empty()->with($policy));

    expect($context->sources->resolver)->toBe($resolver)
        ->and($context->sources->fetcher)->toBe($fetcher)
        ->and($context->policy(stdClass::class))->toBeNull()
        ->and($withPolicies->policy(stdClass::class))->toBe($policy)
        ->and($withPolicies->expression)->toBe($expression);
});

it('builds ProtocolContext via ProtocolContext::from() from a dual-role sources port and policy map', function (): void {
    $expression = Mockery::mock(ExpressionInterface::class);
    $dualSources = Mockery::mock(SourceResolverInterface::class, SourceFetcherInterface::class);
    $client = Mockery::mock(ClientInterface::class);
    $factory = Mockery::mock(RequestFactoryInterface::class, StreamFactoryInterface::class, UriFactoryInterface::class);
    $transport = TransportContext::fromPsrClient($client, $factory);
    $observability = ObservabilityContext::make();
    $policy = new stdClass();

    $context = ProtocolContext::from(
        expression: $expression,
        sources: $dualSources,
        transport: $transport,
        observability: $observability,
        policies: [stdClass::class => $policy],
    );

    expect($context->expression)->toBe($expression)
        ->and($context->sources->resolver)->toBe($dualSources)
        ->and($context->sources->fetcher)->toBe($dualSources)
        ->and($context->transport)->toBe($transport)
        ->and($context->observability)->toBe($observability)
        ->and($context->policy(stdClass::class))->toBe($policy);
});
