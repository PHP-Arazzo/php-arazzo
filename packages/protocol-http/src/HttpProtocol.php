<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\OutputExtractorInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Http\Execution\AsyncApiStepExecutor;
use Alama\Arazzo\Protocol\Http\Execution\DefaultOpenApiExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HttpRuntimeContext;
use Alama\Arazzo\Protocol\Http\Execution\HttpStepExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HttpStepPipeline;
use Alama\Arazzo\Protocol\Http\Execution\OutboundRateLimiter;
use Alama\Arazzo\Protocol\Http\Execution\RequestSchemaValidator;
use Alama\Arazzo\Protocol\Http\Execution\ResponseSchemaValidator;
use Alama\Arazzo\Protocol\Http\Execution\StepOutputExtractor;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\AsyncApiOperationResolver;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationResolver;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Public entry point for wiring HTTP/OpenAPI step execution and operation
 * resolution into a protocol-agnostic workflow runner.
 */
final readonly class HttpProtocol
{
    private OpenApiOperationResolver $operationResolver;

    private function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private SourceResolverInterface $sources,
        private HttpRuntimeContext $runtime,
        private OutboundRateLimiter $rateLimiter = new OutboundRateLimiter(),
    ) {
        $this->operationResolver = OpenApiOperationResolver::make($this->sources);
    }

    public static function make(
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?SourceResolverInterface $sources = null,
        ?ExpressionInterface $expression = null,
    ): self {
        $resolvedClient = $httpClient ?? new Client([
            'connect_timeout' => TransferPolicy::DEFAULT_CONNECT_TIMEOUT,
            'timeout' => TransferPolicy::DEFAULT_TOTAL_TIMEOUT,
        ]);
        $resolvedFactory = $requestFactory ?? new HttpFactory();
        $resolvedSources = $sources ?? Sources::make()->withHttpClient($resolvedClient, $resolvedFactory);
        $runtime = new HttpRuntimeContext($expression ?? Expression::make());

        return new self($resolvedClient, $resolvedFactory, $resolvedSources, $runtime);
    }

    public function withPolicy(HttpPolicy $policy): self
    {
        return new self(
            $this->httpClient,
            $this->requestFactory,
            $this->sources,
            $this->runtime->withPolicy($policy),
            $this->rateLimiter,
        );
    }

    public function withLogger(LoggerInterface $logger): self
    {
        $sources = $this->sources instanceof SourcesInterface
            ? $this->sources->withLogger($logger)
            : $this->sources;

        return new self(
            $this->httpClient,
            $this->requestFactory,
            $sources,
            $this->runtime->withLogger($logger),
            $this->rateLimiter,
        );
    }

    public function withTracer(TracerInterface $tracer): self
    {
        $sources = $this->sources instanceof SourcesInterface
            ? $this->sources->withTracer($tracer)
            : $this->sources;

        return new self(
            $this->httpClient,
            $this->requestFactory,
            $sources,
            $this->runtime->withTracer($tracer),
            $this->rateLimiter,
        );
    }

    public function executor(
        ?bool $strictValidation = null,
    ): OperationExecutorPluginInterface {
        $policy = $strictValidation !== null
            ? $this->runtime->policy->withStrictValidation($strictValidation)
            : $this->runtime->policy;

        $openApiExecutor = (new DefaultOpenApiExecutor(
            $this->httpClient,
            $this->requestFactory,
            $this->runtime->logger,
            $this->runtime->tracer,
            $policy,
        ))->withRateLimiter($this->rateLimiter);

        return (new HttpStepExecutor(
            openApiExecutor: $openApiExecutor,
            operationResolver: $this->operationResolver,
            expression: $this->runtime->expression,
            outputExtractor: $this->outputExtractor(),
            schemaValidator: new ResponseSchemaValidator($this->operationResolver),
            strictDefault: $policy->strictValidation,
            requestValidator: new RequestSchemaValidator($this->operationResolver),
        ))->withPipeline(new HttpStepPipeline($this->runtime->expression, $policy));
    }

    public function asyncExecutor(
        ?PendingCorrelationRegistryInterface $correlations = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?UriFactoryInterface $uriFactory = null,
    ): OperationExecutorPluginInterface {
        $defaultFactory = new HttpFactory();

        return (new AsyncApiStepExecutor(
            pendingCorrelations: $correlations,
            expression: $this->runtime->expression,
            httpClient: $this->httpClient,
            requestFactory: $this->requestFactory,
            streamFactory: $streamFactory ?? $defaultFactory,
            uriFactory: $uriFactory ?? $defaultFactory,
            operationResolver: AsyncApiOperationResolver::make($this->sources),
        ))
            ->withPolicy($this->runtime->policy)
            ->withRateLimiter($this->rateLimiter);
    }

    public function outputExtractor(): OutputExtractorInterface
    {
        return new StepOutputExtractor(
            $this->operationResolver,
            $this->runtime->expression,
        );
    }
}
