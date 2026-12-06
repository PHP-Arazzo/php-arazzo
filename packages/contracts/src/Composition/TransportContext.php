<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * Immutable PSR-18 / PSR-17 transport ports shared across sources and protocol extensions.
 */
final readonly class TransportContext
{
    public function __construct(
        public ClientInterface $httpClient,
        public RequestFactoryInterface $requestFactory,
        public StreamFactoryInterface $streamFactory,
        public UriFactoryInterface $uriFactory,
        public ?PendingCorrelationRegistryInterface $correlations = null,
    ) {}

    public static function fromPsrClient(
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        ?StreamFactoryInterface $streamFactory = null,
        ?UriFactoryInterface $uriFactory = null,
        ?PendingCorrelationRegistryInterface $correlations = null,
    ): self {
        $streams = $streamFactory
            ?? ($requestFactory instanceof StreamFactoryInterface ? $requestFactory : null);

        if ($streams === null) {
            throw new InvalidArgumentException(
                'TransportContext requires a PSR-17 StreamFactoryInterface when requestFactory does not implement it.',
            );
        }

        $uris = $uriFactory
            ?? ($requestFactory instanceof UriFactoryInterface ? $requestFactory : null);

        if ($uris === null) {
            throw new InvalidArgumentException(
                'TransportContext requires a PSR-17 UriFactoryInterface when requestFactory does not implement it.',
            );
        }

        return new self(
            httpClient: $client,
            requestFactory: $requestFactory,
            streamFactory: $streams,
            uriFactory: $uris,
            correlations: $correlations,
        );
    }

    public function withHttpClient(ClientInterface $httpClient): self
    {
        return new self(
            $httpClient,
            $this->requestFactory,
            $this->streamFactory,
            $this->uriFactory,
            $this->correlations,
        );
    }

    public function withCorrelations(PendingCorrelationRegistryInterface $correlations): self
    {
        return new self(
            $this->httpClient,
            $this->requestFactory,
            $this->streamFactory,
            $this->uriFactory,
            $correlations,
        );
    }
}
