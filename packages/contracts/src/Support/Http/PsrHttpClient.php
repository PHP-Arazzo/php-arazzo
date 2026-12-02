<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Support\Http;

use Alama\Arazzo\Contracts\Interfaces\HttpClientInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Adapts a PSR-18 {@see ClientInterface} to the contracts {@see HttpClientInterface}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class PsrHttpClient implements HttpClientInterface
{
    public function __construct(private ClientInterface $client) {}

    public function sendRequest(RequestInterface $request, ?float $timeoutSeconds = null): ResponseInterface
    {
        // PSR-18 clients manage timeout at client configuration level, not per-request.
        unset($timeoutSeconds);

        return $this->client->sendRequest($request);
    }
}
