<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Observability\NullTracer;
use Alama\Arazzo\Contracts\Observability\SpanInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\CredentialType;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcExecutionException;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcPolicyViolationException;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\ProtobufOperationResolver;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcFieldBag;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransfer;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransferMapper;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * Operation protocol plugin executing steps bound to a protobuf-described RPC
 * method (plan F5.1).
 *
 * Dispatched as a specific protocol executor (`isFallback() === false`) ahead
 * of the generic HTTP fallback executor; supports() only claims steps that
 * resolve to a protobuf source.
 *
 * Outcome mapping (plan F5.1): RPC errors (grpc-status / X-Twirp-Error /
 * Connect-Error-Code) and transport failures become failed StepExecutionOutcomes
 * carrying the RPC error keys in the transfer meta; success exposes the
 * RpcResponseTransfer as `responseBody['transfer']`.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class RpcOperationExecutor implements OperationExecutorPluginInterface
{
    private LoggerInterface $logger;

    private TracerInterface $tracer;

    private RpcSafeDispatcher $dispatcher;

    public function __construct(
        private ProtobufOperationResolver $operationResolver,
        private RpcRequestBuilder $requestBuilder,
        ClientInterface $httpClient,
        private RpcResponseTransferMapper $responseMapper,
        private RpcFailureMapper $failureMapper,
    ) {
        $this->logger = new NullLogger();
        $this->tracer = new NullTracer();
        $this->dispatcher = new RpcSafeDispatcher($httpClient, $requestBuilder->streamFactory());
    }

    public function protocol(): string
    {
        return OperationProtocol::Rpc->value;
    }

    public function isFallback(): bool
    {
        return false;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return !$step->hasAction() && $this->operationResolver->supportsStep($step, $document);
    }

    public function preflight(Step $step, ArazzoDocument $document): void
    {
        $resolved = $this->resolve($step, $document);
        if ($resolved->rpcProtocol === null) {
            throw RpcExecutionException::protocolMissing($step->stepId);
        }
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        $resolved = $this->resolve($step, $document);
        $sourcePolicy = $context->getActiveSourcePolicy();

        $span = $this->tracer->startSpan('arazzo.rpc.request', [
            'arazzo.step.id' => $step->stepId,
        ]);

        $timeoutSeconds = $step->flow->timeoutSeconds() ?? $sourcePolicy?->timeoutSeconds();
        $request = null;

        try {
            $request = $this->requestBuilder->build($step, $context, $document, $resolved);
            $request = $this->decorateRequest($request, $sourcePolicy);
            $response = $this->dispatcher->dispatch($request, $timeoutSeconds);
        } catch (RpcPolicyViolationException $e) {
            $this->recordPolicyViolation($step->stepId, $span, $e);

            throw $e;
        } catch (ClientExceptionInterface $e) {
            return $this->recordTransportFailure($step->stepId, $span, $e, $request);
        } catch (Throwable $e) {
            $span->recordException($e);
            $span->setStatus(false, $e->getMessage());
            $span->end();

            throw $e;
        }

        $protocol = $resolved->rpcProtocol;
        if ($protocol === null) {
            $span->setStatus(false, 'rpc_protocol_missing');
            $span->end();

            throw RpcExecutionException::protocolMissing($step->stepId);
        }

        $bags = $resolved->normalized->requestBodies['application/protobuf'] ?? null;
        $responseFields = RpcFieldBag::normalize(is_array($bags) ? ($bags['responseFields'] ?? []) : []);
        $transfer = $this->responseMapper->map($response, $protocol, $responseFields);

        if ($transfer->hasFailure()) {
            $category = $transfer->failureCategory() ?? 'transport';
            $span->setStatus(false, $category);
            $span->end();
            $this->logger->warning('RPC operation returned error.', [
                'step' => $step->stepId,
                'category' => $category,
            ]);

            return $this->failureMapper->map($transfer, $category);
        }

        $statusCode = $transfer->httpStatusCode();
        $span->setAttribute('http.response.status_code', $statusCode);
        $span->setStatus(true);
        $span->end();

        $this->logger->debug('Executed RPC operation.', [
            'step' => $step->stepId,
            'status' => $statusCode,
        ]);

        $outputs = $this->extractOutputs($step, $context, $document, $transfer);

        return StepExecutionOutcome::resolved(
            statusCode: $statusCode,
            outputs: $outputs,
            responseBody: ['transfer' => $transfer],
            responseHeaders: $transfer->headers(),
            rawBody: $transfer->rawPayload(),
        );
    }

    private function decorateRequest(RequestInterface $request, ?SourcePolicy $sourcePolicy): RequestInterface
    {
        if ($sourcePolicy !== null) {
            foreach ($sourcePolicy->headers as $name => $value) {
                if (!$request->hasHeader($name)) {
                    $request = $request->withHeader($name, $value);
                }
            }

            foreach ($sourcePolicy->credentials as $schemeName => $credential) {
                $request = $this->applyCredential($request, $schemeName, $credential);
            }
        }

        $carrier = [];
        $this->tracer->injectContext($carrier);
        foreach ($carrier as $header => $value) {
            $request = $request->withHeader($header, $value);
        }

        return $request;
    }

    private function applyCredential(RequestInterface $request, string $schemeName, Credential $credential): RequestInterface
    {
        if ($credential->type === CredentialType::ApiKey) {
            $header = trim($schemeName);

            return $header !== '' && !$request->hasHeader($header)
                ? $request->withHeader($header, (string) $credential->value)
                : $request;
        }

        if ($request->hasHeader('Authorization')) {
            return $request;
        }

        $authValue = $credential->type === CredentialType::Basic
            ? 'Basic '.base64_encode(((string) $credential->username).':'.((string) $credential->password))
            : ($credential->tokenType ?? 'Bearer').' '.((string) $credential->value);

        return $request->withHeader('Authorization', $authValue);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractOutputs(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        RpcResponseTransfer $transfer,
    ): array {
        if ($step->io->outputs === []) {
            return [];
        }

        $stepContext = $context->withStepResponse($step->stepId, [
            'statusCode' => $transfer->httpStatusCode(),
            'headers' => $transfer->headers(),
            'body' => ['transfer' => $transfer],
            'rawBody' => $transfer->rawPayload(),
        ]);
        $evalContext = new EvaluationContext($stepContext, $step, $document);
        $decodedBody = $transfer->view('json') ?? $transfer->view('proto');
        $bodyData = is_array($decodedBody) ? $decodedBody : [];

        $outputs = [];
        foreach ($step->io->outputs as $name => $spec) {
            $outputs[$name] = $this->evaluateOutput($spec, $evalContext, $bodyData);
        }

        return $outputs;
    }

    /**
     * @param  array<array-key, mixed>  $bodyData
     */
    private function evaluateOutput(mixed $spec, EvaluationContext $evalContext, array $bodyData): mixed
    {
        $expr = $this->requestBuilder->expression();

        if ($spec instanceof Selector) {
            return $expr->evaluateSelector($spec, $evalContext);
        }

        if (!$spec instanceof Expression) {
            return $spec;
        }

        $raw = trim($spec->raw);

        return str_starts_with($raw, '$.')
            ? $expr->jsonPath($raw, $bodyData)
            : $expr->evaluate($spec, $evalContext);
    }

    private function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        try {
            return $this->operationResolver->resolve($step, $document);
        } catch (RuntimeException $e) {
            throw RpcExecutionException::resolutionFailed($step->stepId, $e);
        }
    }

    public function withLogger(LoggerInterface $logger): self
    {
        $clone = clone $this;
        $clone->logger = $logger;

        return $clone;
    }

    public function withTracer(TracerInterface $tracer): self
    {
        $clone = clone $this;
        $clone->tracer = $tracer;

        return $clone;
    }

    public function withSafetyPolicy(RpcOutboundSafetyPolicy $policy): self
    {
        return $this->withSafetyGuard($this->dispatcher->safetyGuard()->withPolicy($policy));
    }

    public function withSafetyGuard(RpcOutboundSafetyGuard $safetyGuard): self
    {
        $clone = clone $this;
        $clone->dispatcher = $this->dispatcher->withSafetyGuard($safetyGuard);

        return $clone;
    }

    private function recordPolicyViolation(string $stepId, SpanInterface $span, RpcPolicyViolationException $error): void
    {
        $details = [
            'code' => $error->getErrorCode(),
            'step' => $stepId,
            'message' => $error->getMessage(),
        ];
        $span->addEvent($error->getErrorCode(), $details);
        $span->recordException($error);
        $span->setStatus(false, $error->getMessage());
        $span->end();
        $this->logger->warning($error->getErrorCode(), $details);
    }

    private function recordTransportFailure(
        string $stepId,
        SpanInterface $span,
        ClientExceptionInterface $error,
        ?RequestInterface $request,
    ): StepExecutionOutcome {
        $span->recordException($error);
        $span->setStatus(false, $error->getMessage());
        $span->end();
        $this->logger->warning('RPC transport request failed.', [
            'step' => $stepId,
            'error' => $error->getMessage(),
        ]);

        return StepExecutionOutcome::failed(
            exception: $error,
            failureCategory: 'transport',
            request: $request !== null ? [
                'method' => $request->getMethod(),
                'url' => (string) $request->getUri(),
            ] : null,
        );
    }
}
