<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Engine\Execution\ReusableParameterResolver;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiResolutionException;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\AsyncApiOperationResolver;
use JsonException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class AsyncApiStepExecutor implements OperationExecutorPluginInterface
{
    private readonly AsyncApiSourcePolicyApplicator $policyApplicator;

    private HttpPolicy $policy;

    private OutboundRateLimiter $rateLimiter;

    private SafeHttpDispatcher $dispatcher;

    public function __construct(
        private ?PendingCorrelationRegistryInterface $pendingCorrelations,
        private ExpressionInterface $expression,
        private ClientInterface $httpClient,
        private ?RequestFactoryInterface $requestFactory = null,
        private ?StreamFactoryInterface $streamFactory = null,
        private ?UriFactoryInterface $uriFactory = null,
        private ?AsyncApiOperationResolver $operationResolver = null,
    ) {
        $this->policyApplicator = new AsyncApiSourcePolicyApplicator();
        $this->policy = HttpPolicy::default();
        $this->rateLimiter = new OutboundRateLimiter();
        $this->dispatcher = new SafeHttpDispatcher($this->httpClient);
    }

    public function withPolicy(HttpPolicy $policy): self
    {
        $copy = clone $this;
        $copy->policy = $policy;

        return $copy;
    }

    public function withRateLimiter(OutboundRateLimiter $rateLimiter): self
    {
        $copy = clone $this;
        $copy->rateLimiter = $rateLimiter;

        return $copy;
    }

    public function withHostResolver(HostResolver $hostResolver): self
    {
        $copy = clone $this;
        $copy->dispatcher = new SafeHttpDispatcher(
            $this->httpClient,
            new OutboundSafetyGuard($hostResolver),
        );

        return $copy;
    }

    public function protocol(): string
    {
        return OperationProtocol::AsyncApi->value;
    }

    public function isFallback(): bool
    {
        return false;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return $step->isAsyncAction();
    }

    public function preflight(Step $step, ArazzoDocument $document): void
    {
        if ($document->specVersion === SpecVersion::V1_0) {
            throw AsyncApiStepException::unsupportedSpecVersion($step->stepId);
        }

        if ($step->isReceiveAction() && $step->target->correlationId === null) {
            throw AsyncApiStepException::missingCorrelationId($step->stepId);
        }

        $this->operationResolver?->resolve($step, $document);
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        if ($document->specVersion === SpecVersion::V1_0) {
            throw AsyncApiStepException::unsupportedSpecVersion($step->stepId);
        }

        if ($step->target->action === 'send') {
            return $this->dispatchSend($step, $context, $document);
        }

        if (!$step->isReceiveAction()) {
            throw AsyncApiStepException::unsupportedAction($step->target->action, $step->stepId);
        }

        if ($step->target->correlationId === null) {
            throw AsyncApiStepException::missingCorrelationId($step->stepId);
        }
        if ($step->target->channelPath === null) {
            throw AsyncApiStepException::missingReceiveChannelPath($step->stepId);
        }

        $correlationId = self::stringify($this->expression->evaluate($step->target->correlationId, new EvaluationContext($context, $step, $document)));

        $resolvedChannel = $this->resolveReceiveChannelTarget($step, $context, $document, $context->getActiveSourcePolicy());

        $this->pendingCorrelations?->create($correlationId, $executionId, $step->stepId, $resolvedChannel, $step->flow->timeout);

        return StepExecutionOutcome::suspended();
    }

    private function dispatchSend(Step $step, WorkflowContext $context, ArazzoDocument $document): StepExecutionOutcome
    {
        $sourcePolicy = $context->getActiveSourcePolicy();
        ['request' => $message, 'sourceName' => $sourceName] = $this->compileMessage($step, $context, $document, $sourcePolicy);
        $message = $this->policyApplicator->applyToRequest($message, $sourcePolicy);
        $credHeaders = $this->policyApplicator->injectedHeaderNames($sourcePolicy);

        $effectivePolicy = $this->policy->forSource($sourceName);
        $timeout = $step->flow->timeoutSeconds() ?? $sourcePolicy?->timeoutSeconds();
        $targetKey = $this->rateLimiter->resolveTargetKey($message, $effectivePolicy->rateLimit->scope);
        $acquired = false;

        try {
            $this->rateLimiter->acquire($targetKey, $effectivePolicy->rateLimit);
            $acquired = true;

            $response = $this->dispatcher->dispatch($message, $effectivePolicy->safety, $timeout, $credHeaders);
        } finally {
            if ($acquired) {
                $this->rateLimiter->release($targetKey);
            }
        }

        return StepExecutionOutcome::resolved($response->getStatusCode(), [], []);
    }

    /**
     * Compiles an outgoing message into a POST request targeting the step's
     * channelPath. Parameters become query arguments (or headers when declared
     * `in: header`); the requestBody payload, with its replacements applied,
     * becomes the JSON body.
     *
     * @return array{request: RequestInterface, sourceName: ?string}
     */
    private function compileMessage(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        ?SourcePolicy $sourcePolicy,
    ): array {
        $factory = $this->requestFactory
            ?? throw ExecutionException::messageFactoryMissing($step->stepId);
        $streams = $this->streamFactory
            ?? throw ExecutionException::messageFactoryMissing($step->stepId);

        // resolveChannelTarget() already raises messageFactoryMissing when the
        // URI factory is absent, so there is nothing to pre-check here.
        ['uri' => $uri, 'sourceName' => $sourceName] = $this->resolveChannelTarget($step, $context, $document, $sourcePolicy);

        $evaluationContext = new EvaluationContext($context, $step, $document);

        $query = [];
        $headers = [];
        $parameters = new ReusableParameterResolver()->resolve($step->io->parameters, $document);
        foreach ($parameters as $parameter) {
            $value = $this->expression->resolveValue($parameter->value, $evaluationContext);

            if ($parameter->in?->value === 'header') {
                $headers[$parameter->name] = self::stringify($value);

                continue;
            }

            $query[$parameter->name] = $value;
        }

        $payload = $this->buildPayload($step, $evaluationContext);

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw AsyncApiStepException::unencodablePayload($step->stepId, $e);
        }

        // Merge step parameters over any query arguments embedded in the channel URI.
        $existing = [];
        parse_str($uri->getQuery(), $existing);

        $target = $uri->withQuery(http_build_query(array_merge($existing, $query)));

        $request = $factory
            ->createRequest('POST', $target)
            ->withHeader('Content-Type', 'application/json');

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return [
            'request' => $request->withBody($streams->createStream($encoded)),
            'sourceName' => $sourceName,
        ];
    }

    /**
     * @return array{uri: UriInterface, sourceName: ?string}
     */
    private function resolveChannelTarget(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        ?SourcePolicy $sourcePolicy,
    ): array {
        $channelPath = $step->target->channelPath
            ?? throw AsyncApiStepException::missingSendChannelPath($step->stepId);

        $uriFactory = $this->uriFactory ?? throw ExecutionException::messageFactoryMissing($step->stepId);

        $resolver = $this->operationResolver ??= AsyncApiOperationResolver::make();
        $resolvedServer = null;
        $sourceName = null;

        try {
            $resolved = $resolver->resolve($step, $document);
            $resolvedServer = $resolved->normalized->resolvedServerUrl;
            if ($document->findSource($resolved->source->name) !== null) {
                $sourceName = $resolved->source->name;
            }
            $targetUrl = $resolver->resolveTargetUrl($step, $context, $document);
        } catch (AsyncApiResolutionException $e) {
            throw $e;
        } catch (\Throwable) {
            $targetUrl = $channelPath;
        }

        $targetUrl = $this->policyApplicator->resolveTargetUrl($targetUrl, $resolvedServer, $sourcePolicy);

        if (preg_match('#^https?://#i', $targetUrl) !== 1) {
            throw ExecutionException::unresolvableChannelTarget($step->stepId, $targetUrl);
        }

        return [
            'uri' => $uriFactory->createUri($targetUrl),
            'sourceName' => $sourceName,
        ];
    }

    private function resolveReceiveChannelTarget(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        ?SourcePolicy $sourcePolicy = null,
    ): string {
        $channelPath = (string) $step->target->channelPath;

        $resolver = $this->operationResolver ??= AsyncApiOperationResolver::make();
        $resolvedServer = null;

        try {
            $resolved = $resolver->resolve($step, $document);
            $resolvedServer = $resolved->normalized->resolvedServerUrl;
            $target = $resolver->resolveTargetUrl($step, $context, $document);
        } catch (AsyncApiResolutionException $e) {
            throw $e;
        } catch (\Throwable) {
            $target = $channelPath;
        }

        return $this->policyApplicator->resolveTargetUrl($target, $resolvedServer, $sourcePolicy);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function buildPayload(Step $step, EvaluationContext $context): array
    {
        $requestBody = $step->io->requestBody;
        $workflowContext = $context->workflowContext instanceof WorkflowContext
            ? $context->workflowContext
            : null;

        return $requestBody !== null && is_array($requestBody->payload)
            ? $this->expression->replacePayload(
                $step,
                $requestBody->payload,
                fn (PayloadReplacement $replacement) => $this->expression->resolveValue($replacement->value, $context),
                $workflowContext,
            )
            : [];
    }

    private static function stringify(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
