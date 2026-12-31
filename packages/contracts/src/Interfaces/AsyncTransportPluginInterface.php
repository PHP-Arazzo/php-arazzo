<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Interfaces;

use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Async\AsyncTransportCapabilities;

/**
 * Wire-transport plugin seam for AsyncAPI channel protocols (HTTP/webhooks,
 * MQTT, MLLP, AMQP, Kafka, etc.).
 */
interface AsyncTransportPluginInterface extends PluginInterface
{
    /**
     * @return list<string>
     */
    public function protocols(): array;

    public function supportsProtocol(string $protocol): bool;

    public function capabilities(): AsyncTransportCapabilities;

    public function send(AsyncOutboundMessage $message): AsyncSendReceipt;

    /**
     * Blocking bounded wait up to `$request->timeoutMs`; returns null on timeout.
     * Push-only transports that cannot block MUST throw a domain exception.
     */
    public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage;
}
