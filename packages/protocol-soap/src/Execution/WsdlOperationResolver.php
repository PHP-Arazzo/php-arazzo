<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Protocol\Soap\Exceptions\WsdlResolutionException;
use Alama\Arazzo\Protocol\Soap\Normalizer\WsdlSourceNormalizer;

/**
 * Resolves WSDL steps against a described WSDL source (plan F4.2).
 *
 * A WSDL step references its operation through `operationName` (Arazzo
 * Specification, Step Object: `operationId`/`operationPath` MUST NOT reference
 * a `wsdl` source). The shared source-name grammar accepts a plain operation
 * name, `$sourceDescriptions.<name>.<op>` and
 * `{$sourceDescriptions.<name>.url}#<op>`. `operationId` is additionally
 * honoured as an internal/back-compat fallback for callers that predate the
 * `operationName` field. The resolver restricts to WSDL-typed sources to keep
 * supportsStep() collision-safe against the HTTP/AsyncAPI executors, then
 * fetches the raw WSDL and normalises it into the operation index.
 *
 * The fetcher is injected by the host (F4.6) so protocol-soap stays
 * vendor-free: a file deployment wires LocalFetcher, a remote one an
 * HttpFetcher built in the host layer.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class WsdlOperationResolver
{
    private const SOURCE_PREFIX = '{$sourceDescriptions.';

    private const INTERP_PREFIX = '${sourceDescriptions.';

    private const SOURCE_URL_SUFFIX = '.url}';

    private const DOTTED_REFERENCE = '/^\$sourceDescriptions\.([^.]+)\.(.+)$/';

    /** @var array<string, array{index: array<string, ResolvedOperation>, allowAbsolute: bool}> */
    private array $cache = [];

    public function __construct(
        private SourceFetcherInterface $fetcher,
        private WsdlSourceNormalizer $normalizer,
    ) {}

    public function supportsStep(Step $step, ArazzoDocument $document): bool
    {
        return self::operationReference($step, $document) !== null;
    }

    public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        $reference = self::operationReference($step, $document);
        if ($reference === null) {
            throw WsdlResolutionException::notWsdlStep($step->stepId);
        }

        [$sourceName, $operationReference] = $reference;
        $source = $document->findSource($sourceName);
        if ($source === null) {
            throw WsdlResolutionException::sourceNotFound($sourceName);
        }

        $basePath = $this->basePath($document);
        $key = WsdlUriCanonicalizer::canonicalize($source->url, $basePath);
        $entry = $this->cache[$key] ?? null;
        $isAbsolute = self::isAbsoluteOrFile($source->url);

        if ($entry === null) {
            $raw = $this->fetcher->fetch($source->url, $basePath);
            $index = $this->normalizer->normalize($source, $raw);
            $this->cache[$key] = ['index' => $index, 'allowAbsolute' => $isAbsolute];
        } elseif ($isAbsolute && !$entry['allowAbsolute']) {
            // Re-enter the fetcher so LocalFetcher/FetchPolicy can reject the absolute escalation.
            $this->fetcher->fetch($source->url, $basePath);
            $this->cache[$key] = ['index' => $entry['index'], 'allowAbsolute' => true];
            $index = $entry['index'];
        } else {
            $index = $entry['index'];
        }

        $resolved = $index[$operationReference] ?? null;
        if ($resolved === null) {
            throw WsdlResolutionException::operationNotFound($operationReference, $sourceName);
        }

        return $resolved->source === $source ? $resolved : self::rebind($resolved, $source);
    }

    private function basePath(ArazzoDocument $document): string
    {
        $self = $document->self;

        return $self !== null && trim($self) !== '' ? trim($self) : (getcwd() ?: '');
    }

    private static function rebind(ResolvedOperation $resolved, SourceDescription $source): ResolvedOperation
    {
        return new ResolvedOperation(
            source: $source,
            normalized: $resolved->normalized,
            rpcProtocol: $resolved->rpcProtocol,
            operationName: $resolved->operationName,
            rpcMethod: $resolved->rpcMethod,
            graphqlOperation: $resolved->graphqlOperation,
            interaction: $resolved->interaction,
        );
    }

    /**
     * Extracts [sourceName, operationReference] when the step names a
     * WSDL-typed source, else null — the shared grammar supports() enforces
     * without fetching.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function operationReference(Step $step, ArazzoDocument $document): ?array
    {
        if ($step->hasAction()) {
            return null;
        }

        // Spec: a `wsdl` source MUST be referenced with `operationName`;
        // `operationId` is honoured as an internal/back-compat fallback.
        $operationReference = $step->target->operationName ?? $step->target->operationId;
        if ($operationReference === null || trim($operationReference) === '') {
            return null;
        }

        if (str_contains($operationReference, '#')) {
            $parsed = self::hashReference($operationReference, $document->specVersion);
            if ($parsed === null) {
                return null;
            }
            [$sourceName, $reference] = $parsed;
        } elseif (preg_match(self::DOTTED_REFERENCE, $operationReference, $matches) === 1) {
            $sourceName = $matches[1];
            $reference = $matches[2];
        } else {
            $nonArazzo = $document->nonArazzoSources();
            if (count($nonArazzo) !== 1) {
                return null;
            }

            $sourceName = $nonArazzo[0]->name;
            $reference = $operationReference;
        }

        $source = $document->findSource($sourceName);

        return $source !== null && $source->isWsdl() ? [$sourceName, $reference] : null;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function hashReference(string $raw, SpecVersion $version): ?array
    {
        $parts = explode('#', $raw, 2);
        $head = $parts[0];
        $reference = trim($parts[1]);
        if ($reference === '') {
            return null;
        }

        $prefixes = [self::SOURCE_PREFIX];
        if ($version === SpecVersion::V1_0) {
            $prefixes[] = self::INTERP_PREFIX;
        }

        foreach ($prefixes as $prefix) {
            if (str_starts_with($head, $prefix) && str_ends_with($head, self::SOURCE_URL_SUFFIX)) {
                $sourceName = substr($head, strlen($prefix), -strlen(self::SOURCE_URL_SUFFIX));

                return $sourceName !== '' ? [$sourceName, $reference] : null;
            }
        }

        return null;
    }

    private static function isAbsoluteOrFile(string $url): bool
    {
        $trimmed = ltrim(trim($url));

        return str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $trimmed) === 1
            || preg_match('#^file:#i', $trimmed) === 1;
    }
}
