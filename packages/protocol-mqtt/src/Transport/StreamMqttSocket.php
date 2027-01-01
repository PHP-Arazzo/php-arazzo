<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

use Alama\Arazzo\Contracts\Exceptions\TransportException;
use Alama\Arazzo\Protocol\Mqtt\Security\PinnedBrokerEndpoint;

/**
 * Production PHP stream-socket implementation wrapping `stream_socket_client`,
 * `stream_select`, `fread`, `fwrite`, and `fclose` with bounded deadlines.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class StreamMqttSocket implements MqttSocketInterface
{
    /**
     * @param  resource  $stream
     */
    private function __construct(
        private mixed $stream,
        private readonly string $targetUrl,
    ) {
        stream_set_blocking($this->stream, false);
    }

    public static function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): self
    {
        $uri = $endpoint->socketUri();
        $options = $endpoint->streamContextOptions();
        $context = $options !== [] ? stream_context_create($options) : stream_context_create();
        $errno = 0;
        $errstr = '';

        $stream = @stream_socket_client(
            $uri,
            $errno,
            $errstr,
            $connectTimeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($stream === false) {
            self::throwConnectError($uri, (int) $errno, (string) $errstr);
        }

        return new self($stream, $uri);
    }

    /**
     * @param  resource  $stream
     */
    public static function fromStream(mixed $stream, string $targetUrl = 'mqtt://stream-pair'): self
    {
        return new self($stream, $targetUrl);
    }

    public function write(string $bytes): void
    {
        $total = strlen($bytes);
        $written = 0;

        while ($written < $total) {
            $chunk = @fwrite($this->stream, substr($bytes, $written));
            if ($chunk === false) {
                throw TransportException::networkError($this->targetUrl, 'MQTT', 'Socket write failed.');
            }

            if ($chunk === 0) {
                $this->waitWritable();

                continue;
            }

            $written += $chunk;
        }
    }

    public function readExact(int $length, ?float $deadline = null): string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $remaining = $deadline !== null ? $deadline - microtime(true) : 10.0;
            if ($remaining <= 0.0 || !$this->waitReadable($remaining)) {
                return $buffer;
            }

            $needed = max(1, $length - strlen($buffer));
            $chunk = @fread($this->stream, $needed);
            if ($chunk === false) {
                throw TransportException::networkError($this->targetUrl, 'MQTT', 'Socket read failed.');
            }

            if ($chunk === '') {
                if (@feof($this->stream)) {
                    return $buffer;
                }

                continue;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    public function waitReadable(float $timeoutSeconds): bool
    {
        if (!is_resource($this->stream)) {
            return false;
        }

        $clamped = max(0.0, $timeoutSeconds);
        $sec = (int) floor($clamped);
        $usec = (int) (($clamped - $sec) * 1_000_000);
        $read = [$this->stream];
        $write = null;
        $except = null;

        $selected = @stream_select($read, $write, $except, $sec, $usec);

        return is_int($selected) && $selected > 0;
    }

    public function isEof(): bool
    {
        return !is_resource($this->stream) || @feof($this->stream);
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
    }

    private function waitWritable(): void
    {
        if ($this->isEof()) {
            throw TransportException::networkError($this->targetUrl, 'MQTT', 'Socket closed while writing.');
        }

        $read = null;
        $write = [$this->stream];
        $except = null;
        $selected = @stream_select($read, $write, $except, 1, 0);

        if ($selected === false || $selected === 0) {
            throw TransportException::timeout($this->targetUrl, 'MQTT');
        }
    }

    private static function throwConnectError(string $uri, int $errno, string $errstr): never
    {
        $detail = $errstr !== '' ? $errstr : "errno {$errno}";
        $lower = strtolower($detail);

        if (str_contains($lower, 'refused')) {
            throw TransportException::connectionRefused($uri, 'CONNECT');
        }

        if (str_contains($lower, 'timed out')) {
            throw TransportException::timeout($uri, 'CONNECT');
        }

        throw TransportException::networkError($uri, 'CONNECT', $detail);
    }
}
