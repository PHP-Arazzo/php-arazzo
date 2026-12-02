<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Interfaces\HttpClientInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Support\Http\PsrHttpClient;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * Immutable transport ports shared across sources and protocol extensions.
 */
final readonly class TransportContext
{
    public function __construct(
        public ClientInterface $psrClient,
        public HttpClientInterface $httpClient,
        public RequestFactoryInterface $requestFactory,
        public StreamFactoryInterface $streamFactory,
        public ?PendingCorrelationRegistryInterface $correlations = null,
    ) {}

    public static function fromPsrClient(
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        ?StreamFactoryInterface $streamFactory = null,
        ?PendingCorrelationRegistryInterface $correlations = null,
    ): self {
        $streams = $streamFactory
            ?? ($requestFactory instanceof StreamFactoryInterface ? $requestFactory : null);

        if ($streams === null) {
            throw new InvalidArgumentException(
                'TransportContext requires a PSR-17 StreamFactoryInterface when requestFactory does not implement it.',
            );
        }

        return new self(
            psrClient: $client,
            httpClient: new PsrHttpClient($client),
            requestFactory: $requestFactory,
            streamFactory: $streams,
            correlations: $correlations,
        );
    }

    public function uriFactory(): ?UriFactoryInterface
    {
        return $this->requestFactory instanceof UriFactoryInterface ? $this->requestFactory : null;
    }

    public function withHttpClient(HttpClientInterface $httpClient): self
    {
        return new self(
            $this->psrClient,
            $httpClient,
            $this->requestFactory,
            $this->streamFactory,
            $this->correlations,
        );
    }

    public function withCorrelations(PendingCorrelationRegistryInterface $correlations): self
    {
        return new self(
            $this->psrClient,
            $this->httpClient,
            $this->requestFactory,
            $this->streamFactory,
            $correlations,
        );
    }
}
