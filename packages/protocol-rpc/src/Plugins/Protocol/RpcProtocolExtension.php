<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Plugins\Protocol;

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcFailureMapper;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcRequestBuilder;
use Alama\Arazzo\Protocol\Rpc\Plugins\SourceNormalizer\ProtoSourceNormalizer;
use Alama\Arazzo\Protocol\Rpc\Protocol\ProtobufOperationResolver;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransferMapper;

/**
 * Registers Protobuf/RPC operation executor and operation resolver.
 */
#[AsProtocolPlugin(OperationProtocol::Rpc)]
final readonly class RpcProtocolExtension implements ProtocolExtensionInterface
{
    public function register(ProtocolContext $context, ProtocolBindings $bindings): ProtocolBindings
    {
        $resolver = new ProtobufOperationResolver(
            $context->sources->fetcher,
            new ProtoSourceNormalizer(),
        );
        $codec = new RpcMessageCodec();

        $executor = new RpcOperationExecutor(
            operationResolver: $resolver,
            requestBuilder: new RpcRequestBuilder(
                $context->transport->requestFactory,
                $context->transport->streamFactory,
                $context->expression,
                $codec,
            ),
            httpClient: $context->transport->httpClient,
            responseMapper: new RpcResponseTransferMapper($codec),
            failureMapper: new RpcFailureMapper(),
        );

        if ($context->observability->logger !== null) {
            $executor = $executor->withLogger($context->observability->logger);
        }

        if ($context->observability->tracer !== null) {
            $executor = $executor->withTracer($context->observability->tracer);
        }

        return $bindings
            ->withExecutor($executor)
            ->withResolver($resolver);
    }
}
