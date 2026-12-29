<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Execution;

use Alama\Arazzo\Engine\Execution\GuzzleCurlPinningInspector;
use Alama\Arazzo\Engine\Execution\PinnedHttpTransport;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcPolicyViolationException;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Dispatches outbound RPC HTTP requests with SSRF target validation,
 * `CURLOPT_RESOLVE` IP pinning on cURL-backed Guzzle handlers, explicit
 * redirect refusal, connect/total timeout enforcement, and bounded streaming
 * response reads.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class RpcSafeDispatcher
{
    public function __construct(
        private ClientInterface $httpClient,
        private StreamFactoryInterface $streamFactory,
        private RpcOutboundSafetyGuard $safetyGuard = new RpcOutboundSafetyGuard(),
    ) {}

    public function safetyGuard(): RpcOutboundSafetyGuard
    {
        return $this->safetyGuard;
    }

    public function withSafetyGuard(RpcOutboundSafetyGuard $safetyGuard): self
    {
        return new self($this->httpClient, $this->streamFactory, $safetyGuard);
    }

    public function dispatch(
        RequestInterface $request,
        ?float $timeoutSeconds = null,
    ): ResponseInterface {
        $policy = $this->safetyGuard->policy();
        $resolvedIps = $this->safetyGuard->assertTargetAllowed($request->getUri());
        $response = $this->sendRequest($request, $policy, $timeoutSeconds, $resolvedIps);

        return $this->validateResponse($request, $response, $policy);
    }

    /**
     * @param  list<string>  $resolvedIps
     */
    private function sendRequest(
        RequestInterface $request,
        RpcOutboundSafetyPolicy $policy,
        ?float $timeoutSeconds,
        array $resolvedIps,
    ): ResponseInterface {
        if (GuzzleCurlPinningInspector::isGuzzleClient($this->httpClient)) {
            return $this->sendGuzzleRequest($request, $policy, $timeoutSeconds, $resolvedIps);
        }

        if (!$policy->allowUnsafeClient) {
            throw RpcPolicyViolationException::nonGuzzleClientRefused((string) $request->getUri());
        }

        return $this->httpClient->sendRequest($request);
    }

    /**
     * @param  list<string>  $resolvedIps
     */
    private function sendGuzzleRequest(
        RequestInterface $request,
        RpcOutboundSafetyPolicy $policy,
        ?float $timeoutSeconds,
        array $resolvedIps,
    ): ResponseInterface {
        $url = (string) $request->getUri();
        $curlResolve = PinnedHttpTransport::buildCurlResolve($request, $resolvedIps);
        $canPin = GuzzleCurlPinningInspector::canEnforceCurlResolve($this->httpClient);

        if ($curlResolve !== null && !$canPin && self::requiresIpPinning($policy)) {
            throw RpcPolicyViolationException::unpinnedDispatchRefused($url);
        }

        $stream = !($curlResolve !== null && $canPin && GuzzleCurlPinningInspector::needsBufferedPinning($this->httpClient));
        $options = PinnedHttpTransport::buildGuzzleOptions(
            request: $request,
            connectTimeout: $policy->connectTimeout,
            totalTimeout: $timeoutSeconds ?? $policy->timeoutSeconds,
            curlResolve: ($curlResolve !== null && $canPin) ? $curlResolve : null,
            stream: $stream,
        );

        $response = PinnedHttpTransport::invokeGuzzleRequest($this->httpClient, $request, $options);
        if ($response === null) {
            throw RpcPolicyViolationException::nonGuzzleClientRefused($url);
        }

        return $response;
    }

    private function validateResponse(
        RequestInterface $request,
        ResponseInterface $response,
        RpcOutboundSafetyPolicy $policy,
    ): ResponseInterface {
        $url = (string) $request->getUri();
        $statusCode = $response->getStatusCode();

        if (PinnedHttpTransport::isRedirectStatus($statusCode)) {
            $response->getBody()->close();

            throw RpcPolicyViolationException::redirectRefused(
                $url,
                $statusCode,
                trim($response->getHeaderLine('Location')),
            );
        }

        $buffer = PinnedHttpTransport::readBoundedBody($response, $policy->maxResponseBytes);
        if ($buffer === null) {
            throw RpcPolicyViolationException::responseTooLarge($url, $policy->maxResponseBytes);
        }

        return $response->withBody($this->streamFactory->createStream($buffer));
    }

    private static function requiresIpPinning(RpcOutboundSafetyPolicy $policy): bool
    {
        return !$policy->allowUnsafeClient
            && ($policy->blockLinkLocal || $policy->blockPrivateNetworks);
    }
}
