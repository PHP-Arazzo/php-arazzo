<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;

/**
 * Dispatches compiled AsyncAPI HTTP requests through {@see SafeHttpDispatcher}
 * and {@see OutboundRateLimiter}, enforcing SSRF, redirect, and byte-cap rules.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class HttpAsyncDispatcher
{
    private SafeHttpDispatcher $dispatcher;

    private OutboundRateLimiter $rateLimiter;

    private HttpPolicy $policy;

    public function __construct(
        private ClientInterface $httpClient,
        private HttpAsyncRequestBuilder $requestBuilder,
        ?HttpPolicy $policy = null,
        ?OutboundRateLimiter $rateLimiter = null,
        ?SafeHttpDispatcher $dispatcher = null,
    ) {
        $this->policy = $policy ?? HttpPolicy::default();
        $this->rateLimiter = $rateLimiter ?? new OutboundRateLimiter();
        $this->dispatcher = $dispatcher ?? new SafeHttpDispatcher($this->httpClient);
    }

    public static function fromTransport(?TransportContext $transport = null, ?HttpPolicy $policy = null): self
    {
        if ($transport === null) {
            $client = new Client([
                'connect_timeout' => TransferPolicy::DEFAULT_CONNECT_TIMEOUT,
                'timeout' => TransferPolicy::DEFAULT_TOTAL_TIMEOUT,
            ]);

            return new self($client, HttpAsyncRequestBuilder::default(), $policy);
        }

        return new self(
            httpClient: $transport->httpClient,
            requestBuilder: new HttpAsyncRequestBuilder(
                $transport->requestFactory,
                $transport->streamFactory,
                $transport->uriFactory,
            ),
            policy: $policy,
        );
    }

    public function withPolicy(HttpPolicy $policy): self
    {
        return new self($this->httpClient, $this->requestBuilder, $policy, $this->rateLimiter, $this->dispatcher);
    }

    public function withRateLimiter(OutboundRateLimiter $rateLimiter): self
    {
        return new self($this->httpClient, $this->requestBuilder, $this->policy, $rateLimiter, $this->dispatcher);
    }

    public function withHostResolver(HostResolver $hostResolver): self
    {
        return new self(
            $this->httpClient,
            $this->requestBuilder,
            $this->policy,
            $this->rateLimiter,
            new SafeHttpDispatcher($this->httpClient, new OutboundSafetyGuard($hostResolver)),
        );
    }

    public function dispatch(AsyncOutboundMessage $message): AsyncSendReceipt
    {
        ['request' => $request, 'credHeaders' => $credHeaders] = $this->requestBuilder->build($message);

        $effectivePolicy = $this->policy->forSource($message->target->sourceName);
        $targetKey = $this->rateLimiter->resolveTargetKey($request, $effectivePolicy->rateLimit->scope);
        $acquired = false;

        try {
            $this->rateLimiter->acquire($targetKey, $effectivePolicy->rateLimit);
            $acquired = true;

            $response = $this->dispatcher->dispatch(
                $request,
                $effectivePolicy->safety,
                $message->timeoutSeconds,
                $credHeaders,
            );
        } finally {
            if ($acquired) {
                $this->rateLimiter->release($targetKey);
            }
        }

        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[(string) $name] = implode(', ', $values);
        }

        return new AsyncSendReceipt(
            statusCode: $response->getStatusCode(),
            headers: $headers,
            payload: null,
        );
    }
}
