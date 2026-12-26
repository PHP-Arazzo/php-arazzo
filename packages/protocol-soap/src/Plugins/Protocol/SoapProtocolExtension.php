<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Plugins\Protocol;

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Protocol\Soap\Execution\SoapFaultMapper;
use Alama\Arazzo\Protocol\Soap\Execution\SoapOperationExecutor;
use Alama\Arazzo\Protocol\Soap\Execution\SoapRequestBuilder;
use Alama\Arazzo\Protocol\Soap\Execution\WsdlOperationResolver;
use Alama\Arazzo\Protocol\Soap\Normalizer\WsdlSourceNormalizer;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Protocol\Soap\Resolver\XPathReplacementTargetResolver;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransferMapper;

/**
 * Registers SOAP/WSDL operation executor and source normalizer.
 */
#[AsProtocolPlugin(OperationProtocol::Soap)]
final readonly class SoapProtocolExtension implements ProtocolExtensionInterface
{
    public function __construct(
        private ?SoapPolicy $policy = null,
    ) {}

    public function withPolicy(SoapPolicy $policy): self
    {
        return new self($policy);
    }

    public function register(ProtocolContext $context, ProtocolBindings $bindings): ProtocolBindings
    {
        $normalizer = new WsdlSourceNormalizer();
        $resolver = new WsdlOperationResolver(
            $context->sources->fetcher,
            $normalizer,
        );

        $executor = new SoapOperationExecutor(
            operationResolver: $resolver,
            requestBuilder: new SoapRequestBuilder(
                $context->transport->requestFactory,
                $context->transport->streamFactory,
                $context->expression,
                new XPathReplacementTargetResolver(),
            ),
            httpClient: $context->transport->httpClient,
            responseMapper: new SoapResponseTransferMapper(),
            faultMapper: new SoapFaultMapper(),
        );

        $policy = $context->policy(SoapPolicy::class) ?? $this->policy;
        if ($policy !== null) {
            $executor = $executor->withPolicy($policy);
        }

        if ($context->observability->logger !== null) {
            $executor = $executor->withLogger($context->observability->logger);
        }

        if ($context->observability->tracer !== null) {
            $executor = $executor->withTracer($context->observability->tracer);
        }

        return $bindings
            ->withExecutor($executor)
            ->withSourceNormalizer($normalizer);
    }
}
