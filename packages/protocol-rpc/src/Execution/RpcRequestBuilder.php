<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\RequestCompiler;
use Alama\Arazzo\Engine\Execution\ReusableParameterResolver;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcExecutionException;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcFieldBag;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcWireProfile;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds the POST request for a resolved RPC operation (plan F5.1).
 *
 * - endpoint: derived strictly from the active SourcePolicy::server() (when
 *   configured, with serverVariables substitution) or the operation's
 *   resolvedServerUrl. Step parameters named `url` or `endpoint` never
 *   override the transport destination URI.
 * - content-type: the canonical wire profile value per rpcProtocol variant.
 * - body: the protobuf-encoded request message, 5-byte framed for grpc,
 *   grpc-web, and streaming connect, and raw for twirp and unary connect.
 *   Message fields are the resolved step inputs minus `in: metadata`
 *   parameters (which become request headers).
 *
 * rpcProtocol lives on the step target; a null discriminator here is an
 * authoring error naming the four supported variants.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class RpcRequestBuilder
{
    public function __construct(
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private ExpressionInterface $expression,
        private RpcMessageCodec $codec,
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
    ): RequestInterface {
        $protocol = $resolved->rpcProtocol;
        if ($protocol === null) {
            throw RpcExecutionException::protocolMissing($step->stepId);
        }

        $bags = $resolved->normalized->requestBodies['application/protobuf'] ?? null;
        if (!is_array($bags) || !is_array($bags['requestFields'] ?? null)) {
            throw RpcExecutionException::requestBodyMissing($step->stepId);
        }

        $compiled = (new RequestCompiler($this->expression))->compile(new EvaluationContext($context, $step, $document));
        $inputs = $compiled['resolvedInputs'];

        $target = $this->resolveTarget($context, $resolved);
        if ($target === null || $target === '') {
            throw RpcExecutionException::targetEndpointMissing($step->stepId);
        }

        $metadataHeaders = $this->metadataHeaders($step, $document, $inputs);
        $requestFields = RpcFieldBag::normalize($bags['requestFields']);
        $messageFields = $this->mergeMessageFields(array_diff_key($inputs, $metadataHeaders), $compiled['payload']->body);

        $isStreaming = self::isStreamingMethod($bags);
        $profile = RpcWireProfile::fromProtocol($protocol);
        $message = $this->codec->encodeBinary($requestFields, $messageFields);
        $body = $profile->framesMessages($isStreaming) ? $this->codec->frame($message) : $message;

        $request = $this->requestFactory->createRequest('POST', $target);
        $uri = $request->getUri();
        $methodPath = $this->resolveMethodPath($bags, $resolved);
        $request = $request->withUri($uri->withPath($this->appendRpcPath($uri->getPath(), $methodPath, $protocol)));
        $request = $request->withHeader('Content-Type', $profile->requestContentType($isStreaming));

        foreach ($metadataHeaders as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request->withBody($this->streamFactory->createStream($body));
    }

    /**
     * @param  array<array-key, mixed>  $bags
     */
    private static function isStreamingMethod(array $bags): bool
    {
        return ($bags['requestStreaming'] ?? false) === true
            || ($bags['responseStreaming'] ?? false) === true;
    }

    /**
     * @param  array<array-key, mixed>  $bags
     */
    private function resolveMethodPath(array $bags, ResolvedOperation $resolved): string
    {
        $service = self::bagString($bags, 'service');
        $method = self::bagString($bags, 'method');
        if ($service !== '' && $method !== '') {
            $pkg = self::bagString($bags, 'package');

            return $pkg !== '' ? $pkg.'.'.$service.'/'.$method : $service.'/'.$method;
        }

        return ltrim($resolved->rpcMethod ?? $resolved->normalized->path, '/');
    }

    /**
     * @param  array<array-key, mixed>  $bags
     */
    private static function bagString(array $bags, string $key): string
    {
        $value = $bags[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    private function appendRpcPath(string $currentPath, string $methodPath, RpcProtocol $protocol): string
    {
        $trimmed = ltrim($methodPath, '/');
        if ($trimmed === '') {
            return $currentPath;
        }

        $basePath = rtrim($currentPath, '/');
        if (str_ends_with($basePath, '/'.$trimmed) || str_ends_with($basePath, '.'.$trimmed)) {
            return $currentPath;
        }

        $suffix = $protocol === RpcProtocol::Twirp && !str_ends_with($basePath, '/twirp')
            ? '/twirp/'.$trimmed
            : '/'.$trimmed;

        return $basePath.$suffix;
    }

    /**
     * @param  array<string, mixed>  $paramFields
     * @return array<string, mixed>
     */
    private function mergeMessageFields(array $paramFields, mixed $payloadBody): array
    {
        if (!is_array($payloadBody)) {
            return $paramFields;
        }

        $bodyFields = [];
        foreach ($payloadBody as $key => $value) {
            if (is_string($key)) {
                $bodyFields[$key] = $value;
            }
        }

        return array_merge($paramFields, $bodyFields);
    }

    private function resolveTarget(WorkflowContext $context, ResolvedOperation $resolved): ?string
    {
        $sourcePolicy = $context->getActiveSourcePolicy();
        $policyServer = $sourcePolicy?->server();
        $target = ($policyServer !== null && $policyServer !== '')
            ? $policyServer
            : $resolved->normalized->resolvedServerUrl;

        if ($target === null || $target === '' || $sourcePolicy === null) {
            return $target;
        }

        foreach ($sourcePolicy->serverVariables() as $varName => $value) {
            $target = str_replace('{'.$varName.'}', $value, $target);
        }

        return $target;
    }

    /**
     * Every `in: metadata` parameter becomes a request header; its evaluated
     * value is taken from the compiler's resolved inputs.
     *
     * @param  array<string, mixed>  $inputs
     * @return array<string, string>
     */
    private function metadataHeaders(Step $step, ArazzoDocument $document, array $inputs): array
    {
        $headers = [];
        $parameters = (new ReusableParameterResolver())->resolve($step->io->parameters, $document);

        foreach ($parameters as $parameter) {
            if ($parameter->in !== ParameterIn::Metadata) {
                continue;
            }

            $value = $inputs[$parameter->name] ?? $parameter->value;
            if (is_scalar($value)) {
                $headers[$parameter->name] = (string) $value;
            }
        }

        return $headers;
    }
}
