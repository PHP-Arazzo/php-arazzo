<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Plugins\AsyncTransport;

use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Async\AsyncTransportCapabilities;
use Alama\Arazzo\Contracts\Attributes\AsAsyncTransportPlugin;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\HttpAsyncDispatcher;
use Alama\Arazzo\Protocol\Http\Execution\OutboundRateLimiter;
use Alama\Arazzo\Protocol\Http\Execution\SafeHttpDispatcher;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;

/**
 * Push-only HTTP/HTTPS wire transport for AsyncAPI channels, routing outbound
 * deliveries through {@see SafeHttpDispatcher}.
 */
#[AsAsyncTransportPlugin(['http', 'https'])]
final readonly class HttpAsyncTransport implements AsyncTransportPluginInterface
{
    public function __construct(
        private HttpAsyncDispatcher $dispatcher,
    ) {}

    public static function make(
        ?TransportContext $transport = null,
        ?HttpPolicy $policy = null,
    ): self {
        return new self(HttpAsyncDispatcher::fromTransport($transport, $policy));
    }

    public function withPolicy(HttpPolicy $policy): self
    {
        return new self($this->dispatcher->withPolicy($policy));
    }

    public function withRateLimiter(OutboundRateLimiter $rateLimiter): self
    {
        return new self($this->dispatcher->withRateLimiter($rateLimiter));
    }

    public function withHostResolver(HostResolver $hostResolver): self
    {
        return new self($this->dispatcher->withHostResolver($hostResolver));
    }

    public function name(): string
    {
        return 'http-async';
    }

    public function priority(): int
    {
        return 0;
    }

    /**
     * @return list<string>
     */
    public function protocols(): array
    {
        return ['http', 'https'];
    }

    public function supportsProtocol(string $protocol): bool
    {
        return in_array(strtolower(trim($protocol)), ['http', 'https'], true);
    }

    public function capabilities(): AsyncTransportCapabilities
    {
        return new AsyncTransportCapabilities(blockingReceive: false);
    }

    public function send(AsyncOutboundMessage $message): AsyncSendReceipt
    {
        return $this->dispatcher->dispatch($message);
    }

    public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage
    {
        throw AsyncApiStepException::blockingReceiveUnsupported(
            $request->target->protocol,
            $request->target->channelAddress !== '' ? $request->target->channelAddress : $request->target->targetUrl,
        );
    }
}
