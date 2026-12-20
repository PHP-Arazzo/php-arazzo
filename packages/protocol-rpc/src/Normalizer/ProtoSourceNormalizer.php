<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Normalizer;

use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;

/**
 * Port (D2): the RPC sibling of OpenApiSourceNormalizer and
 * WsdlSourceNormalizer — turns a described protobuf source + raw `.proto`
 * content into a ResolvedOperation index for the source registry. Ships in
 * protocol-rpc because `.proto` reading is the DF11/D5 vendored-codec
 * exception: it never moves to arazzo-sources.
 *
 * Index keys mirror the RPC source-qualified reference grammar
 * (`$sourceDescriptions.<name>.<Service>/<Method>`, plain `<Service>/<Method>`
 * for a single source), matching ProtobufOperationResolver's accepted
 * references.
 *
 * rpcProtocol is a step-object property (spec PR #556), so the index carries
 * it as null and ProtobufOperationResolver re-wraps the operation with the
 * step's discriminator at resolve time.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class ProtoSourceNormalizer implements SourceNormalizerInterface
{
    public function sourceType(): SourceType
    {
        return SourceType::Protobuf;
    }

    /**
     * @return array<string, ResolvedOperation>
     */
    public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
    {
        $parsed = (new ProtoParser())->parse($rawContent);

        $index = [];
        foreach ($parsed->services as $service) {
            foreach ($service->methods as $method) {
                $qualified = $service->methodReference($method, $parsed->package);
                $unqualified = $service->methodReference($method, '');
                $resolved = $this->resolveOperation($source, $parsed, $service, $method);

                $index[$qualified] = $resolved;
                $index['$sourceDescriptions.'.$source->name.'.'.$qualified] = $resolved;

                if ($unqualified !== $qualified) {
                    $index[$unqualified] = $resolved;
                    $index['$sourceDescriptions.'.$source->name.'.'.$unqualified] = $resolved;
                }
            }
        }

        return $index;
    }

    private function resolveOperation(
        SourceDescription $source,
        ProtoDocument $parsed,
        ProtoService $service,
        ProtoMethod $method,
    ): ResolvedOperation {
        $reference = $service->methodReference($method, $parsed->package);
        $normalized = new NormalizedOpenApiOperation(
            path: $reference,
            method: 'POST',
            resolvedServerUrl: $source->url,
            requestBodies: [
                'application/protobuf' => [
                    'package' => $parsed->package,
                    'service' => $service->name,
                    'method' => $method->name,
                    'requestType' => $method->requestType,
                    'responseType' => $method->responseType,
                    'requestStreaming' => $method->requestStreaming,
                    'responseStreaming' => $method->responseStreaming,
                    'requestFields' => array_map(static fn (ProtoField $field): array => $field->toArray(), $parsed->messageFields($method->requestType)),
                    'responseFields' => array_map(static fn (ProtoField $field): array => $field->toArray(), $parsed->messageFields($method->responseType)),
                ],
            ],
            responses: [
                'application/protobuf' => [
                    'responseType' => $method->responseType,
                ],
            ],
        );

        return new ResolvedOperation($source, $normalized, rpcMethod: $reference);
    }
}
