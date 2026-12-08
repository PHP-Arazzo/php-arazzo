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
            // Skip remote URLs to avoid HTTP timeouts during validation.
            // Remote source content cannot be used for action-type checking anyway.
            if (str_starts_with($source->url, 'http://') || str_starts_with($source->url, 'https://')) {
                $resolutions[$source->name] = SourceResolution::unreadable(
                    $source->name,
                    $source->url,
                    'Remote source not resolved during validation.'
                );
                continue;
            }

            if ($source->type !== null && !$source->type->isJsonOrYaml()) {
                [$resolution, $operationKeys] = $this->inspectRawSource($source, $document, $effectiveBasePath);
            } else {
                $resolution = $this->inspectStructuredSource($source, $effectiveBasePath);
                $operationKeys = $this->extractStructuredOperations($source, $resolution, $document);
            }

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
        ArazzoDocument $document,
        string $basePath,
    ): array {
        /** @var SourceType $type */
        $type = $source->type;

        try {
            $rawContent = $this->sources->fetch($source->url, $basePath);
        } catch (Throwable $e) {
            return [SourceResolution::unreadable($source->name, $source->url, $e->getMessage()), null];
        }

        $normalizer = $this->sources->findNormalizer($type);
        if ($normalizer === null) {
            return [SourceResolution::valid($source->name, $source->url, $type), null];
        }

        try {
            $normalized = $normalizer->normalize($source, $rawContent, $document);
        } catch (Throwable $e) {
            return [SourceResolution::unparseable($source->name, $source->url, $e->getMessage()), null];
        }

        return [SourceResolution::valid($source->name, $source->url, $type), array_keys($normalized)];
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

    private function inspectStructuredSource(SourceDescription $source, string $basePath): SourceResolution
    {
        try {
            $resolvedDoc = $this->sources->resolve($source, $basePath);
        } catch (SourceParseException $e) {
            return SourceResolution::unparseable($source->name, $source->url, $e->getMessage());
        } catch (Throwable $e) {
            return SourceResolution::unreadable($source->name, $source->url, $e->getMessage());
        }

        $detectedType = SourceDescription::inferFromContent($resolvedDoc->content);

        if ($source->type !== null) {
            if ($detectedType === null || $detectedType !== $source->type) {
                return SourceResolution::typeMismatch($source->name, $source->url, $source->type, $detectedType);
            }

            return SourceResolution::valid($source->name, $source->url, $detectedType, $resolvedDoc);
        }

        if ($detectedType === null) {
            return SourceResolution::typeInferenceFailed(
                $source->name,
                $source->url,
                "Failed to infer source type for '{$source->name}': unrecognized document format",
            );
        }

        return SourceResolution::valid($source->name, $source->url, $detectedType, $resolvedDoc);
    }
}
