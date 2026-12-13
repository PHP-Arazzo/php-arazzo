<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Inspection;

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Data\SourceInspectionResult;
use Alama\Arazzo\Contracts\Data\SourceResolution;
use Alama\Arazzo\Contracts\Data\SourceResolutionCollection;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Sources\Exceptions\SourceParseException;
use Alama\Arazzo\Sources\Resolver\RawSourceFormat;
use Alama\Arazzo\Sources\Resolver\UriReferenceResolver;
use Alama\Arazzo\Sources\Sources;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class SourceInspector
{
    public function __construct(
        private Sources $sources,
        private LoggerInterface $logger,
    ) {}

    public function inspect(ArazzoDocument $document, string $basePath = ''): SourceInspectionResult
    {
        $effectiveBasePath = $basePath;
        if ($document->self !== null && trim($document->self) !== '') {
            $effectiveBasePath = UriReferenceResolver::resolve(trim($document->self), $basePath);
        }

        $resolutions = [];
        $knownOperations = KnownOperations::none();

        foreach ($document->sourceDescriptions as $source) {
            $rawType = RawSourceFormat::detect($source->type, $source->url);
            [$resolution, $operationKeys] = $rawType !== null
                ? $this->inspectRawSource($source, $rawType, $document, $effectiveBasePath)
                : $this->inspectResolvedSource($source, $document, $effectiveBasePath);

            $resolutions[$source->name] = $resolution;
            if ($operationKeys !== null) {
                $knownOperations = $knownOperations->withSource($source->name, $operationKeys);
            }
        }

        return new SourceInspectionResult(
            SourceResolutionCollection::fromArray($resolutions, isResolved: true),
            $knownOperations,
        );
    }

    /**
     * @return array{0: SourceResolution, 1: ?list<string>}
     */
    private function inspectRawSource(
        SourceDescription $source,
        SourceType $type,
        ArazzoDocument $document,
        string $basePath,
    ): array {
        try {
            $rawContent = $this->sources->fetch($source->url, $basePath);
        } catch (Throwable $e) {
            return [SourceResolution::unreadable($source->name, $source->url, $e->getMessage()), null];
        }

        return $this->normalizeRawContent($source, $type, $rawContent, $document);
    }

    /**
     * @return array{0: SourceResolution, 1: ?list<string>}
     */
    private function normalizeRawContent(
        SourceDescription $source,
        SourceType $type,
        string $rawContent,
        ArazzoDocument $document,
    ): array {
        $normalizer = $this->sources->findNormalizer($type);
        if ($normalizer === null) {
            return [SourceResolution::valid($source->name, $source->url, $type), null];
        }

        $effectiveSource = $source->type === null
            ? new SourceDescription($source->name, $source->url, $type)
            : $source;

        try {
            $normalized = $normalizer->normalize($effectiveSource, $rawContent, $document);
        } catch (Throwable $e) {
            return [SourceResolution::unparseable($source->name, $source->url, $e->getMessage()), null];
        }

        return [SourceResolution::valid($source->name, $source->url, $type), array_keys($normalized)];
    }

    /**
     * @return array{0: SourceResolution, 1: ?list<string>}
     */
    private function inspectResolvedSource(
        SourceDescription $source,
        ArazzoDocument $document,
        string $basePath,
    ): array {
        try {
            $resolvedDoc = $this->sources->resolve($source, $basePath);
        } catch (SourceParseException $e) {
            return [SourceResolution::unparseable($source->name, $source->url, $e->getMessage()), null];
        } catch (Throwable $e) {
            return [SourceResolution::unreadable($source->name, $source->url, $e->getMessage()), null];
        }

        $rawContent = RawSourceFormat::extractRawContent($resolvedDoc);
        if ($rawContent !== null && $resolvedDoc->type !== null) {
            $typeError = $this->resolveTypeError($source, $resolvedDoc->type);

            return $typeError !== null
                ? [$typeError, null]
                : $this->normalizeRawContent($source, $resolvedDoc->type, $rawContent, $document);
        }

        $detectedType = SourceDescription::inferFromContent($resolvedDoc->content);
        $typeError = $this->resolveTypeError($source, $detectedType);
        if ($typeError !== null) {
            return [$typeError, null];
        }

        $resolution = SourceResolution::valid($source->name, $source->url, $detectedType, $resolvedDoc);

        return [$resolution, $this->extractStructuredOperations($source, $resolution, $document)];
    }

    private function resolveTypeError(SourceDescription $source, ?SourceType $detectedType): ?SourceResolution
    {
        if ($source->type !== null) {
            return ($detectedType === null || $detectedType !== $source->type)
                ? SourceResolution::typeMismatch($source->name, $source->url, $source->type, $detectedType)
                : null;
        }

        if ($detectedType === null) {
            return SourceResolution::typeInferenceFailed(
                $source->name,
                $source->url,
                "Failed to infer source type for '{$source->name}': unrecognized document format",
            );
        }

        return null;
    }

    /**
     * @return ?list<string>
     */
    private function extractStructuredOperations(
        SourceDescription $source,
        SourceResolution $resolution,
        ArazzoDocument $document,
    ): ?array {
        if (!$resolution->isOk() || $resolution->document === null) {
            return null;
        }

        $type = $resolution->detectedType ?? $source->type;
        if ($type === null) {
            return null;
        }

        $normalizer = $this->sources->findNormalizer($type);
        if ($normalizer === null) {
            return null;
        }

        try {
            $rawContent = json_encode($resolution->document->content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $effectiveSource = $source->type === null
                ? new SourceDescription($source->name, $source->url, $type)
                : $source;

            return array_keys($normalizer->normalize($effectiveSource, $rawContent, $document));
        } catch (Throwable $e) {
            $this->logger->warning('Failed to normalize source operations during inspection.', [
                'source' => $source->name,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
