<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Protocol;

use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;

/**
 * The four-variant dispatch table (plan F5.1): turns the step's rpcProtocol
 * discriminator into the wire behaviour of one protocol package.
 *
 *   variant   | canonical request Content-Type                  | framing            | status kind | error-code wire home
 *   grpc      | application/grpc                                | 5-byte             | int         | grpc-status header
 *   grpc-web  | application/grpc-web+proto                      | 5-byte + 0x80 trl  | int         | grpc-status header/trailer
 *   twirp     | application/protobuf                            | raw                | string      | HTTP 4xx/5xx JSON {code, msg}
 *   connect   | application/proto (unary) / connect+proto (str) | raw / 5-byte (str) | string      | HTTP 4xx/5xx JSON {code, message}
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
enum RpcWireProfile: string
{
    case Grpc = 'grpc';

    case GrpcWeb = 'grpc-web';

    case Twirp = 'twirp';

    case Connect = 'connect';

    public static function fromProtocol(RpcProtocol $protocol): self
    {
        return match ($protocol) {
            RpcProtocol::Grpc => self::Grpc,
            RpcProtocol::GrpcWeb => self::GrpcWeb,
            RpcProtocol::Twirp => self::Twirp,
            RpcProtocol::Connect => self::Connect,
        };
    }

    /**
     * The canonical request Content-Type emitted by RpcRequestBuilder.
     */
    public function requestContentType(bool $streaming = false): string
    {
        return match ($this) {
            self::Grpc => 'application/grpc',
            self::GrpcWeb => 'application/grpc-web+proto',
            self::Twirp => 'application/protobuf',
            self::Connect => $streaming ? 'application/connect+proto' : 'application/proto',
        };
    }

    /**
     * Whether the body carries the 5-byte length-prefixed envelope (flag + length).
     */
    public function framesMessages(bool $streaming = false): bool
    {
        return $this === self::Grpc
            || $this === self::GrpcWeb
            || ($this === self::Connect && $streaming);
    }

    /**
     * Whether response bodies may carry in-band 0x80 trailer frames (gRPC-Web).
     */
    public function supportsTrailerFrames(): bool
    {
        return $this === self::GrpcWeb;
    }

    /**
     * Whether `$response.status#/code` is an integer code (grpc-style
     * `grpc-status`) rather than a string error code (twirp/connect).
     */
    public function statusIsInteger(): bool
    {
        return $this === self::Grpc || $this === self::GrpcWeb;
    }

    /**
     * Header names to consult, in order, for the RPC status/error code.
     *
     * @return list<string>
     */
    public function statusHeaders(): array
    {
        return match ($this) {
            self::Grpc, self::GrpcWeb => ['grpc-status'],
            self::Twirp, self::Connect => [],
        };
    }

    /**
     * JSON error payload field carrying the human-readable error message for
     * protocols that encode errors in HTTP 4xx/5xx JSON bodies.
     */
    public function jsonErrorMessageKey(): ?string
    {
        return match ($this) {
            self::Twirp => 'msg',
            self::Connect => 'message',
            self::Grpc, self::GrpcWeb => null,
        };
    }

    /**
     * Parses a Twirp (`{code, msg}`) or Connect (`{code, message}`) JSON error
     * payload returned on HTTP 4xx/5xx responses.
     *
     * @param  array<string, string>  $headers
     * @return array{code: string, message: ?string}|null
     */
    public function parseJsonError(array $headers, string $rawBody): ?array
    {
        $messageKey = $this->jsonErrorMessageKey();
        $contentType = strtolower($headers['content-type'] ?? '');
        if ($messageKey === null || $rawBody === '' || ($contentType !== '' && !str_contains($contentType, 'json'))) {
            return null;
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return null;
        }

        $code = $decoded['code'] ?? null;
        if (!is_string($code) || trim($code) === '') {
            return null;
        }

        $rawMessage = $decoded[$messageKey] ?? null;

        return [
            'code' => trim($code),
            'message' => is_string($rawMessage) ? $rawMessage : null,
        ];
    }

    /**
     * Parses a `grpc-status` header/trailer value into a non-negative integer,
     * returning null when absent and false when non-numeric or out of range.
     *
     * @param  array<string, string>  $source
     */
    public static function readGrpcStatus(array $source): int|false|null
    {
        if (!array_key_exists('grpc-status', $source)) {
            return null;
        }

        $trimmed = trim($source['grpc-status']);
        if (preg_match('/^\d+$/', $trimmed) !== 1) {
            return false;
        }

        $normalized = ltrim($trimmed, '0') ?: '0';
        $value = (int) $normalized;

        return (string) $value === $normalized ? $value : false;
    }
}
