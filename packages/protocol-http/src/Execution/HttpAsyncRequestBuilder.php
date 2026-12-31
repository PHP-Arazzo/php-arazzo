<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use GuzzleHttp\Psr7\HttpFactory;
use JsonException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * Compiles an {@see AsyncOutboundMessage} into a PSR-7 HTTP POST request with
 * {@see AsyncApiSourcePolicyApplicator} credentials and headers applied.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class HttpAsyncRequestBuilder
{
    private AsyncApiSourcePolicyApplicator $policyApplicator;

    public function __construct(
        private ?RequestFactoryInterface $requestFactory = null,
        private ?StreamFactoryInterface $streamFactory = null,
        private ?UriFactoryInterface $uriFactory = null,
        ?AsyncApiSourcePolicyApplicator $policyApplicator = null,
    ) {
        $this->policyApplicator = $policyApplicator ?? new AsyncApiSourcePolicyApplicator();
    }

    public static function default(): self
    {
        $factory = new HttpFactory();

        return new self($factory, $factory, $factory);
    }

    /**
     * @return array{request: RequestInterface, credHeaders: list<string>}
     */
    public function build(AsyncOutboundMessage $message): array
    {
        $stepId = $message->stepId !== '' ? $message->stepId : 'asyncapi-send';
        $targetUrl = $message->target->targetUrl;

        if (preg_match('#^https?://#i', $targetUrl) !== 1) {
            throw ExecutionException::unresolvableChannelTarget($stepId, $targetUrl);
        }

        $factory = $this->requestFactory ?? throw ExecutionException::messageFactoryMissing($stepId);
        $streams = $this->streamFactory ?? throw ExecutionException::messageFactoryMissing($stepId);
        $uriFactory = $this->uriFactory ?? throw ExecutionException::messageFactoryMissing($stepId);

        $uri = $uriFactory->createUri($targetUrl);
        $existing = [];
        parse_str($uri->getQuery(), $existing);
        $target = $uri->withQuery(http_build_query(array_merge($existing, $message->envelope->query)));

        try {
            $encoded = json_encode($message->envelope->payload ?? [], JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw AsyncApiStepException::unencodablePayload($stepId, $e);
        }

        $request = $factory
            ->createRequest('POST', $target)
            ->withHeader('Content-Type', $message->envelope->contentType ?? 'application/json');

        foreach ($message->envelope->headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $request = $request->withBody($streams->createStream($encoded));
        $request = $this->policyApplicator->applyToRequest($request, $message->sourcePolicy);

        return [
            'request' => $request,
            'credHeaders' => $this->policyApplicator->injectedHeaderNames($message->sourcePolicy),
        ];
    }
}
