<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ResponseValidatorInterface;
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
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapExecutionException;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapPolicyViolationException;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransfer;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransferMapper;
use Alama\Arazzo\Protocol\Soap\Validation\XsdResponseValidator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * Operation protocol plugin executing steps bound to a WSDL-described SOAP
 * operation (plan F4.2).
 *
 * Dispatched as a specific protocol executor (`isFallback() === false`) ahead
 * of the generic HTTP fallback executor; supports() only claims steps that
 * resolve to a WSDL source.
 *
 * Outcome mapping (plan F4.2): SOAP faults (HTTP 200 with a fault envelope)
 * and transport failures become failed StepExecutionOutcomes carrying
 * `{'soap.faultcode', 'soap.faultstring'}` in the transfer meta; success
 * exposes the SoapResponseTransfer as `responseBody['transfer']`.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SoapOperationExecutor implements OperationExecutorPluginInterface
{
    private LoggerInterface $logger;

    private TracerInterface $tracer;

    private SoapPolicy $policy;

    private SoapSafeDispatcher $dispatcher;

    private ?ResponseValidatorInterface $responseValidator = null;

    public function __construct(
        private WsdlOperationResolver $operationResolver,
        private SoapRequestBuilder $requestBuilder,
        ClientInterface $httpClient,
        private SoapResponseTransferMapper $responseMapper,
        private SoapFaultMapper $faultMapper,
    ) {
        $this->logger = new NullLogger();
        $this->tracer = new NullTracer();
        $this->policy = SoapPolicy::default();
        $this->dispatcher = new SoapSafeDispatcher($httpClient, $requestBuilder->streamFactory());
    }

    public function protocol(): string
    {
        return OperationProtocol::Soap->value;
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
        $this->resolve($step, $document);
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        $resolved = $this->resolve($step, $document);
        $sourcePolicy = $context->getActiveSourcePolicy();

        $span = $this->tracer->startSpan('arazzo.soap.request', [
            'arazzo.step.id' => $step->stepId,
        ]);

        $timeoutSeconds = $step->flow->timeoutSeconds() ?? $sourcePolicy?->timeoutSeconds();
        $request = null;

        try {
            $request = $this->requestBuilder->build($step, $context, $document, $resolved, $executionId);
            $request = $this->decorateRequest($request, $sourcePolicy);
            $response = $this->dispatcher->dispatch($request, $this->policy, $timeoutSeconds);
        } catch (SoapPolicyViolationException $e) {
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

        $transfer = $this->responseMapper->map($response);

        if ($transfer->hasFailure()) {
            $category = $transfer->failureCategory() ?? 'transport';
            $span->setStatus(false, $category);
            $span->end();
            $this->logger->warning('SOAP operation returned fault or transport error.', [
                'step' => $step->stepId,
                'category' => $category,
            ]);

            return $this->faultMapper->map($transfer, $category);
        }

        $statusCode = $transfer->httpStatusCode();

        try {
            $this->validateResponse($step, $sourcePolicy, $response->getHeaderLine('Content-Type'), $transfer, $document);
        } catch (Throwable $e) {
            $span->recordException($e);
            $span->setStatus(false, $e->getMessage());
            $span->end();

            throw $e;
        }

        $span->setAttribute('http.response.status_code', $statusCode);
        $span->setStatus(true);
        $span->end();

        $this->logger->debug('Executed SOAP operation.', [
            'step' => $step->stepId,
            'status' => $statusCode,
        ]);

        $outputs = $this->extractOutputs($step, $context, $document, $transfer);

        return StepExecutionOutcome::resolved(
            statusCode: $statusCode,
            outputs: $outputs,
            responseBody: ['transfer' => $transfer],
            responseHeaders: $transfer->headers(),
            rawBody: $transfer->rawXmlBody(),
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

    private function validateResponse(
        Step $step,
        ?SourcePolicy $sourcePolicy,
        string $contentType,
        SoapResponseTransfer $transfer,
        ArazzoDocument $document,
    ): void {
        $strict = $step->flow->strictValidation ?? $sourcePolicy?->strictValidation();
        $enabled = $strict ?? ($this->responseValidator !== null);
        if (!$enabled) {
            return;
        }

        $validator = $this->responseValidator ?? new XsdResponseValidator($this->operationResolver);
        $validator->validateResponseSchema($step, $transfer->httpStatusCode(), $contentType, $transfer->view('xml'), $document);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractOutputs(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        SoapResponseTransfer $transfer,
    ): array {
        if ($step->io->outputs === []) {
            return [];
        }

        $stepContext = $context->withStepResponse($step->stepId, [
            'statusCode' => $transfer->httpStatusCode(),
            'headers' => $transfer->headers(),
            'body' => ['transfer' => $transfer],
            'rawBody' => $transfer->rawXmlBody(),
        ]);
        $evalContext = new EvaluationContext($stepContext, $step, $document);

        $outputs = [];
        foreach ($step->io->outputs as $name => $spec) {
            $outputs[$name] = $this->evaluateOutput($spec, $evalContext, $transfer);
        }

        return $outputs;
    }

    private function evaluateOutput(mixed $spec, EvaluationContext $evalContext, SoapResponseTransfer $transfer): mixed
    {
        $expr = $this->requestBuilder->expression();

        if ($spec instanceof Selector) {
            return $expr->evaluateSelector($spec, $evalContext);
        }

        if (!$spec instanceof Expression) {
            return $spec;
        }

        $raw = trim($spec->raw);
        if (str_starts_with($raw, '/') && $transfer->hasView('xml')) {
            return $expr->xpath($raw, $transfer->view('xml'));
        }

        return $expr->evaluate($spec, $evalContext);
    }

    private function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        try {
            return $this->operationResolver->resolve($step, $document);
        } catch (RuntimeException $e) {
            throw SoapExecutionException::resolutionFailed($step->stepId, $e);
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

    public function withPolicy(SoapPolicy $policy): self
    {
        $clone = clone $this;
        $clone->policy = $policy;

        return $clone;
    }

    public function withHostResolver(SoapHostResolver $hostResolver): self
    {
        $clone = clone $this;
        $clone->dispatcher = $this->dispatcher->withSafetyGuard(new SoapOutboundSafetyGuard($hostResolver));

        return $clone;
    }

    public function withResponseValidator(?ResponseValidatorInterface $validator): self
    {
        $clone = clone $this;
        $clone->responseValidator = $validator;

        return $clone;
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
        $this->logger->warning('SOAP transport request failed.', [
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

    private function recordPolicyViolation(string $stepId, SpanInterface $span, SoapPolicyViolationException $error): void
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
}
