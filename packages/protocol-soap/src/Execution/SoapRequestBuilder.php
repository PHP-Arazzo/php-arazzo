<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\ReplacementTargetResolverInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\RequestCompiler;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapExecutionException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds the POST request for a resolved SOAP operation from the step's
 * resolved parameters (plan F4.2).
 *
 * - endpoint: derived strictly from explicit `SourcePolicy::server()` (when
 *   configured) or the WSDL port location; step parameters (`url`, `location`)
 *   never override the transport destination.
 * - soapAction: WSDL binding SOAPAction, overridable via a `soapAction`
 *   parameter (consumed for request headers and omitted from the body).
 * - SOAP 1.1: Content-Type `text/xml; charset=utf-8` + SOAPAction header.
 * - SOAP 1.2: Content-Type `application/soap+xml; charset=utf-8` (`action=`
 *   parameter) and no SOAPAction header.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SoapRequestBuilder
{
    /** @var list<string> */
    private const array OVERRIDE_PARAMETERS = ['soapAction'];

    public function __construct(
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private ExpressionInterface $expression,
        private ?ReplacementTargetResolverInterface $replacementResolver = null,
    ) {}

    public function expression(): ExpressionInterface
    {
        return $this->expression;
    }

    public function streamFactory(): StreamFactoryInterface
    {
        return $this->streamFactory;
    }

    public function build(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        ResolvedOperation $resolved,
        string $executionId,
    ): RequestInterface {
        $normalized = $resolved->normalized;
        $bags = $normalized->requestBodies['application/xml'] ?? null;
        if (!is_array($bags)) {
            throw SoapExecutionException::requestBodyMissing($step->stepId);
        }

        $soapVersion = is_string($bags['soapVersion'] ?? null) ? $bags['soapVersion'] : '1.1';
        $namespace = is_string($bags['namespace'] ?? null) ? $bags['namespace'] : '';
        if ($namespace === '') {
            throw SoapExecutionException::namespaceMissing($step->stepId);
        }

        $evalContext = new EvaluationContext($context, $step, $document);
        $compiled = (new RequestCompiler($this->expression))->compile($evalContext);
        $inputs = $compiled['resolvedInputs'];

        $target = $this->resolveTargetEndpoint($context, $normalized->resolvedServerUrl);
        if ($target === null) {
            throw SoapExecutionException::targetEndpointMissing($step->stepId);
        }

        $soapAction = $this->override($inputs, 'soapAction') ?? $this->declaredSoapAction($resolved);
        $operationName = $resolved->operationName ?? $normalized->path;
        $compiledBody = is_array($compiled['payload']->body) ? $compiled['payload']->body : null;
        $body = $this->resolveBody($step, $evalContext, $inputs, $compiledBody);
        $envelope = is_string($body)
            ? SoapEnvelope::fromXml($body)
            : SoapEnvelope::build($operationName, $namespace, $body, $executionId, $soapVersion);

        $this->applyReplacements($evalContext, $envelope);

        $request = $this->requestFactory->createRequest('POST', $target);
        $request = $request->withBody($this->streamFactory->createStream((string) $envelope));

        return $this->applyMediaHeaders($request, $soapVersion, $soapAction);
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<array-key, mixed>|null  $compiledBody
     * @return string|array<string, mixed>
     */
    private function resolveBody(Step $step, EvaluationContext $evalContext, array $inputs, ?array $compiledBody): string|array
    {
        $payload = $compiledBody;
        if ($payload === null && $step->io->requestBody?->payload !== null) {
            $payload = $this->expression->resolveValue($step->io->requestBody->payload, $evalContext);
        }

        if (is_string($payload) && str_starts_with(ltrim($payload), '<')) {
            return $payload;
        }

        $fields = array_diff_key($inputs, array_flip(self::OVERRIDE_PARAMETERS));
        if (!is_array($payload)) {
            return $fields;
        }

        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $fields[$key] = $value;
            }
        }

        return $fields;
    }

    private function resolveTargetEndpoint(WorkflowContext $context, ?string $wsdlEndpoint): ?string
    {
        $sourcePolicy = $context->getActiveSourcePolicy();
        $policyServer = $sourcePolicy?->server();
        $target = ($policyServer !== null && trim($policyServer) !== '')
            ? trim($policyServer)
            : ($wsdlEndpoint !== null && trim($wsdlEndpoint) !== '' ? trim($wsdlEndpoint) : null);

        if ($target === null || $sourcePolicy === null) {
            return $target;
        }

        foreach ($sourcePolicy->serverVariables() as $varName => $value) {
            $target = str_replace('{'.$varName.'}', $value, $target);
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $inputs
     */
    private function override(array $inputs, string $name): ?string
    {
        $value = $inputs[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    private function declaredSoapAction(ResolvedOperation $resolved): ?string
    {
        $soapAction = $resolved->normalized->headerParameters['SOAPAction']['value'] ?? null;

        return is_string($soapAction) ? $soapAction : null;
    }

    /**
     * Applies the step's xpath-typed payload replacements to the built envelope
     * (plan F4.6). Targets of other selector types (jsonpointer/jsonpath)
     * address array-shaped bodies and are handled by RequestCompiler /
     * PayloadReplacer instead; only DOM-resolvable xpath targets land here.
     */
    private function applyReplacements(EvaluationContext $evaluationContext, SoapEnvelope $envelope): void
    {
        $resolver = $this->replacementResolver;
        $replacements = $evaluationContext->step?->io->requestBody->replacements ?? [];

        if ($resolver === null || $replacements === []) {
            return;
        }

        foreach ($replacements as $replacement) {
            $type = $replacement->selectorType();

            if ($type === null || !$resolver->supports($type)) {
                continue;
            }

            $value = $this->expression->resolveValue($replacement->value, $evaluationContext);
            $resolver->resolve($envelope->dom(), $replacement->target, $value);
        }
    }

    private function applyMediaHeaders(RequestInterface $request, string $soapVersion, ?string $soapAction): RequestInterface
    {
        $action = $this->normalizeAction($soapAction);

        if ($soapVersion === '1.2') {
            $contentType = 'application/soap+xml; charset=utf-8';
            if ($action !== '') {
                $contentType .= '; action="'.self::escapeAction($action).'"';
            }

            return $request->withHeader('Content-Type', $contentType);
        }

        return $request
            ->withHeader('Content-Type', 'text/xml; charset=utf-8')
            ->withHeader('SOAPAction', '"'.self::escapeAction($action).'"');
    }

    private function normalizeAction(?string $action): string
    {
        if ($action === null) {
            return '';
        }

        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $action));
        while (strlen($clean) >= 2 && $clean[0] === '"' && $clean[strlen($clean) - 1] === '"') {
            $clean = trim(substr($clean, 1, -1));
        }

        return $clean;
    }

    private static function escapeAction(string $action): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $action);
    }
}
