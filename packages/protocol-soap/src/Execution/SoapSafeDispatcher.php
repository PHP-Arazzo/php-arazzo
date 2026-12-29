<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

use Alama\Arazzo\Engine\Execution\GuzzleCurlPinningInspector;
use Alama\Arazzo\Engine\Execution\PinnedHttpTransport;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapPolicyViolationException;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Dispatches outbound SOAP HTTP requests with SSRF target validation,
 * `CURLOPT_RESOLVE` IP pinning on cURL-backed Guzzle handlers, explicit
 * redirect refusal, connect/total timeout enforcement, and bounded streaming
 * response reads.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class SoapSafeDispatcher
{
    public function __construct(
        private ClientInterface $httpClient,
        private StreamFactoryInterface $streamFactory,
        private SoapOutboundSafetyGuard $safetyGuard = new SoapOutboundSafetyGuard(),
    ) {}

    public function withSafetyGuard(SoapOutboundSafetyGuard $safetyGuard): self
    {
        return new self($this->httpClient, $this->streamFactory, $safetyGuard);
    }

    public function dispatch(
        RequestInterface $request,
        SoapPolicy $policy,
        ?float $timeoutSeconds = null,
    ): ResponseInterface {
        $resolvedIps = $this->safetyGuard->assertTargetAllowed($request->getUri(), $policy);
        $response = $this->sendRequest($request, $policy, $timeoutSeconds, $resolvedIps);

        return $this->validateResponse($request, $response, $policy);
    }

    /**
     * @param  list<string>  $resolvedIps
     */
    private function sendRequest(
        RequestInterface $request,
        SoapPolicy $policy,
        ?float $timeoutSeconds,
        array $resolvedIps,
    ): ResponseInterface {
        if (GuzzleCurlPinningInspector::isGuzzleClient($this->httpClient)) {
            return $this->sendGuzzleRequest($request, $policy, $timeoutSeconds, $resolvedIps);
        }

        if (!$policy->allowUnsafeClient) {
            throw SoapPolicyViolationException::nonGuzzleClientRefused((string) $request->getUri());
        }

        return $this->httpClient->sendRequest($request);
    }

    /**
     * @param  list<string>  $resolvedIps
     */
    private function sendGuzzleRequest(
        RequestInterface $request,
        SoapPolicy $policy,
        ?float $timeoutSeconds,
        array $resolvedIps,
    ): ResponseInterface {
        $url = (string) $request->getUri();
        $curlResolve = PinnedHttpTransport::buildCurlResolve($request, $resolvedIps);
        $canPin = GuzzleCurlPinningInspector::canEnforceCurlResolve($this->httpClient);

        if ($curlResolve !== null && !$canPin && self::requiresIpPinning($policy)) {
            throw SoapPolicyViolationException::unpinnedDispatchRefused($url);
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
            throw SoapPolicyViolationException::nonGuzzleClientRefused($url);
        }

        return $response;
    }

    private function validateResponse(
        RequestInterface $request,
        ResponseInterface $response,
        SoapPolicy $policy,
    ): ResponseInterface {
        $url = (string) $request->getUri();
        $statusCode = $response->getStatusCode();

        if (PinnedHttpTransport::isRedirectStatus($statusCode)) {
            $response->getBody()->close();

            throw SoapPolicyViolationException::redirectRefused(
                $url,
                $statusCode,
                trim($response->getHeaderLine('Location')),
            );
        }

        $buffer = PinnedHttpTransport::readBoundedBody($response, $policy->maxResponseBytes);
        if ($buffer === null) {
            throw SoapPolicyViolationException::responseTooLarge($url, $policy->maxResponseBytes);
        }

        return $response->withBody($this->streamFactory->createStream($buffer));
    }

    private static function requiresIpPinning(SoapPolicy $policy): bool
    {
        return !$policy->allowUnsafeClient
            && ($policy->blockLinkLocal || $policy->blockPrivateNetworks);
    }
}
