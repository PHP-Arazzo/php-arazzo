<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\OpenApiPayload;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Psr\Http\Message\RequestInterface as Psr7Request;
use Psr\Http\Message\ResponseInterface;

/**
 * The Request Compiler's home behind the protocol-executor seams: one
 * implementation of "parameters + payload -> request inputs" and of
 * "response -> canonical record", consumed by every HTTP pipeline
 * (sync StepExecutor and queued HttpStepExecutor) so request shapes
 * cannot drift between adapters.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class RequestCompiler
{
    public function __construct(
        private ExpressionInterface $expression,
    ) {}

    /**
     * Resolves reusable parameters, evaluates every runtime value, applies
     * payload replacements, and routes values into the payload buckets.
     *
     * @return array{payload: OpenApiPayload, resolvedInputs: array<string, mixed>}
     */
    public function compile(EvaluationContext $evaluationContext): array
    {
        $step = $evaluationContext->step;
        if ($step === null) {
            throw ExecutionException::missingCompilationContext('step');
        }

        $document = $evaluationContext->document;
        if ($document === null) {
            throw ExecutionException::missingCompilationContext('document');
        }

        $parameters = new ReusableParameterResolver()->resolve($step->io->parameters, $document);
        $routed = $this->routeParameters($parameters, $evaluationContext);
        $body = $this->compileBody($step, $evaluationContext);

        $payload = new OpenApiPayload(
            path: $routed['path'],
            query: $routed['query'],
            header: $routed['header'],
            cookie: $routed['cookie'],
            auto: $routed['auto'],
            body: $body,
            bodyMediaType: $this->resolveContentType($step, $routed['header']),
        );

        return ['payload' => $payload, 'resolvedInputs' => $routed['resolvedInputs']];
    }

    /**
     * @param  array<Parameter>  $parameters
     * @return array{
     *     path: array<string, mixed>,
     *     query: array<string, mixed>,
     *     header: array<string, mixed>,
     *     cookie: array<string, mixed>,
     *     auto: array<string, mixed>,
     *     resolvedInputs: array<string, mixed>
     * }
     */
    private function routeParameters(array $parameters, EvaluationContext $evaluationContext): array
    {
        $resolvedInputs = [];
        $path = [];
        $query = [];
        $header = [];
        $cookie = [];
        $auto = [];

        foreach ($parameters as $param) {
            $val = $this->expression->resolveValue($param->value, $evaluationContext);

            $resolvedInputs[$param->name] = $val;

            match ($param->in->value ?? 'auto') {
                'query' => $query[$param->name] = $val,
                'header' => $header[$param->name] = $val,
                'path' => $path[$param->name] = $val,
                'cookie' => $cookie[$param->name] = $val,
                default => $auto[$param->name] = $val,
            };
        }

        if ($cookie !== []) {
            $header = $this->mergeCookieHeader($header, $cookie);
        }

        return [
            'path' => $path,
            'query' => $query,
            'header' => $header,
            'cookie' => $cookie,
            'auto' => $auto,
            'resolvedInputs' => $resolvedInputs,
        ];
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $cookie
     * @return array<string, mixed>
     */
    private function mergeCookieHeader(array $header, array $cookie): array
    {
        $existing = [];
        foreach ($header as $key => $val) {
            if (strcasecmp($key, 'Cookie') === 0) {
                unset($header[$key]);
                if (is_scalar($val) && (string) $val !== '') {
                    $existing[] = (string) $val;
                }
            }
        }

        $serialized = (new ParameterSerializer())->serialize('cookie', [], $cookie);
        $header['Cookie'] = implode('; ', [...$existing, ...array_values($serialized)]);

        return $header;
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function resolveContentType(Step $step, array $header): ?string
    {
        $contentType = $step->io->requestBody !== null
            ? $step->io->requestBody->contentType
            : ($header['Content-Type'] ?? $header['content-type'] ?? null);

        return is_string($contentType) ? $contentType : null;
    }

    private function compileBody(Step $step, EvaluationContext $evaluationContext): mixed
    {
        $requestBody = $step->io->requestBody;
        if ($requestBody === null || $requestBody->payload === null) {
            return null;
        }

        $rawPayload = $requestBody->payload;
        $payloadBody = is_array($rawPayload)
            ? $this->resolveBodyValues($rawPayload, $evaluationContext)
            : $this->expression->resolveValue($rawPayload, $evaluationContext);

        if (!is_array($payloadBody)) {
            return $payloadBody;
        }

        $workflowContext = $evaluationContext->workflowContext instanceof WorkflowContext
            ? $evaluationContext->workflowContext
            : null;

        return $this->expression->replacePayload(
            $step,
            $payloadBody,
            fn (PayloadReplacement $replacement) => $this->expression->resolveValue($replacement->value, $evaluationContext),
            $workflowContext,
        );
    }

    /**
     * Resolves runtime expressions in every string value of a request body,
     * preserving keys, list order, nesting and non-string scalars.
     *
     * Payload values are resolved before replacements are applied, so a
     * replacement can still overwrite any node the document declares.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<array-key, mixed>
     */
    private function resolveBodyValues(array $body, EvaluationContext $evaluationContext): array
    {
        $resolved = [];

        foreach ($body as $key => $value) {
            if (is_array($value)) {
                $resolved[$key] = $this->resolveBodyValues($value, $evaluationContext);

                continue;
            }

            $resolved[$key] = is_string($value)
                ? $this->expression->resolveValue($value, $evaluationContext)
                : $value;
        }

        return $resolved;
    }

    /**
     * Canonical request-record shape shared by all adapters.
     *
     * @return array<string, mixed>
     */
    public function requestRecord(?Psr7Request $captured, OpenApiPayload $payload): array
    {
        $queryParams = [];
        parse_str($captured?->getUri()->getQuery() ?? '', $queryParams);

        return [
            'method' => $captured?->getMethod(),
            'url' => (string) $captured?->getUri(),
            'query' => $queryParams,
            'path' => $payload->path,
            'headers' => self::flattenHeaders($captured?->getHeaders() ?? []),
            'body' => is_array($payload->body) ? $payload->body : [],
        ];
    }

    /**
     * Canonical response decode shared by all adapters.
     *
     * @return array{statusCode: int, headers: array<string, string>, body: array<string, mixed>, rawBody: string, contentType: string}
     */
    public function decodeResponse(ResponseInterface $response): array
    {
        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);
        $body = is_array($decoded) ? $decoded : [];

        /** @var array<string, mixed> $body */
        return [
            'statusCode' => $response->getStatusCode(),
            'headers' => self::flattenHeaders($response->getHeaders()),
            'body' => $body,
            'rawBody' => $rawBody,
            'contentType' => $response->getHeaderLine('Content-Type'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string>
     */
    public static function flattenHeaders(array $headers): array
    {
        $flat = [];

        foreach ($headers as $name => $values) {
            if (!is_string($name) || !is_array($values)) {
                continue;
            }

            $flat[$name] = implode(', ', array_map(
                static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
                $values,
            ));
        }

        return $flat;
    }
}
