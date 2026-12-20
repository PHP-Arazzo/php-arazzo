<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Transfer;

use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcCodecException;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcWireProfile;
use Psr\Http\Message\ResponseInterface;

/**
 * Maps a raw PSR-7 RPC response into an `RpcResponseTransfer` running the
 * four-variant wire status rules:
 *
 *   - grpc: a numeric `grpc-status` header yields the integer status code
 *     (0 = OK, non-zero = meta['rpc.error'] + grpc-message detail); non-numeric
 *     values are rejected as transport errors rather than cast to 0.
 *   - grpc-web: extracts `0x80` trailer frames in addition to HTTP headers so
 *     in-band `grpc-status`/`grpc-message` errors on HTTP 200 are reported.
 *   - twirp: HTTP 4xx/5xx JSON `{code, msg}` bodies yield the string RPC error
 *     code and message.
 *   - connect: HTTP 4xx/5xx JSON `{code, message}` bodies yield the string RPC
 *     error code and message.
 *   - without an RPC code: a non-2xx HTTP status becomes meta['error'].
 *
 * Body views: JSON content-types decode into view('json'); everything else
 * is a (un)framed protobuf payload decoded with the described response fields
 * into view('proto'). Unreadable bodies set meta['error'].
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class RpcResponseTransferMapper
{
    public function __construct(
        private readonly RpcMessageCodec $codec,
    ) {}

    /**
     * @param  list<array{name: string, type: string, number: int, repeated: bool}>  $responseFields
     */
    public function map(ResponseInterface $response, RpcProtocol $protocol, array $responseFields): RpcResponseTransfer
    {
        $headers = $this->flattenHeaders($response->getHeaders());
        $rawBody = (string) $response->getBody();
        $profile = RpcWireProfile::fromProtocol($protocol);
        $framed = $this->extractFrames($profile, $headers, $rawBody);

        [$status, $meta, $merged] = $this->statusOf($profile, $headers, $framed['trailers'], $response->getStatusCode(), $rawBody);
        [$views, $meta] = $this->viewsOf($merged, $rawBody, $meta, $responseFields, $framed);

        return new RpcResponseTransfer($status, $merged, $rawBody, $views, $meta);
    }

    /**
     * Runs the four-variant status rules across headers, gRPC-Web 0x80 trailer
     * frames, and Twirp/Connect HTTP 4xx/5xx JSON error bodies.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $trailers
     * @return array{0: int|string, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function statusOf(RpcWireProfile $profile, array $headers, array $trailers, int $httpStatus, string $rawBody): array
    {
        if ($profile->statusIsInteger()) {
            return $this->grpcStatusOf($profile, $headers, $trailers, $httpStatus, $rawBody);
        }

        if ($httpStatus < 400) {
            return [$httpStatus, [], $headers];
        }

        $jsonError = $profile->parseJsonError($headers, $rawBody);
        if ($jsonError !== null) {
            return [
                $jsonError['code'],
                ['rpc.error' => $jsonError['code'], 'rpc.message' => $jsonError['message']],
                $headers,
            ];
        }

        return [$httpStatus, ['error' => "HTTP {$httpStatus}"], $headers];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $trailers
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function grpcStatusOf(RpcWireProfile $profile, array $headers, array $trailers, int $httpStatus, string $rawBody): array
    {
        $headerCode = RpcWireProfile::readGrpcStatus($headers);
        if ($headerCode === false) {
            return $this->invalidGrpcResponse('header', $headers['grpc-status'], $httpStatus, $headers);
        }

        $merged = array_merge($headers, $trailers);
        $trailerCode = RpcWireProfile::readGrpcStatus($trailers);
        if ($trailerCode === false) {
            return $this->invalidGrpcResponse('trailer', $trailers['grpc-status'], $httpStatus, $merged);
        }

        $grpcCode = $this->selectGrpcCode($headerCode, $trailerCode);

        return $this->resolveGrpcStatus($profile, $grpcCode, $httpStatus, $merged, $rawBody);
    }

    /**
     * @param  array<string, string>  $merged
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function resolveGrpcStatus(RpcWireProfile $profile, ?int $grpcCode, int $httpStatus, array $merged, string $rawBody): array
    {
        if ($grpcCode === null) {
            return [$httpStatus, $httpStatus >= 400 ? ['error' => "HTTP {$httpStatus}"] : [], $merged];
        }

        if ($grpcCode === 0) {
            return [0, [], $merged];
        }

        $defaultMsg = $profile->supportsTrailerFrames() ? '' : $rawBody;
        $rawMsg = $merged['grpc-message'] ?? $defaultMsg;

        return [$grpcCode, ['rpc.error' => $grpcCode, 'rpc.message' => rawurldecode($rawMsg)], $merged];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function invalidGrpcResponse(string $origin, string $raw, int $httpStatus, array $headers): array
    {
        return [
            $httpStatus >= 400 ? $httpStatus : 500,
            ['error' => "Invalid non-numeric grpc-status {$origin} value '{$raw}'."],
            $headers,
        ];
    }

    private function selectGrpcCode(?int $headerCode, ?int $trailerCode): ?int
    {
        if ($trailerCode !== null && $trailerCode !== 0) {
            return $trailerCode;
        }

        return $headerCode ?? $trailerCode;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{ok: bool, message: ?string, trailers: array<string, string>}
     */
    private function extractFrames(RpcWireProfile $profile, array $headers, string $rawBody): array
    {
        if ($rawBody === '' || !$profile->framesMessages() || $this->isJsonContentType($headers)) {
            return ['ok' => true, 'message' => $rawBody, 'trailers' => []];
        }

        $parsed = $this->codec->unframeWithTrailers($rawBody);
        if ($parsed === null || (!$profile->supportsTrailerFrames() && $parsed['message'] === null)) {
            return ['ok' => false, 'message' => null, 'trailers' => []];
        }

        return [
            'ok' => true,
            'message' => $parsed['message'],
            'trailers' => $profile->supportsTrailerFrames() ? $parsed['trailers'] : [],
        ];
    }

    /**
     * Decodes the body into views: JSON content-types into view('json'),
     * framed/raw protobuf into view('proto'). Empty bodies and failed
     * responses carry no views; an unframeable or malformed protobuf body
     * adds meta['error'].
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $meta
     * @param  list<array{name: string, type: string, number: int, repeated: bool}>  $responseFields
     * @param  array{ok: bool, message: ?string, trailers: array<string, string>}  $framed
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function viewsOf(array $headers, string $rawBody, array $meta, array $responseFields, array $framed): array
    {
        if ($rawBody === '' || isset($meta['rpc.error']) || isset($meta['error'])) {
            return [[], $meta];
        }

        if ($this->isJsonContentType($headers)) {
            $decoded = json_decode($rawBody, true);

            return [['json' => is_array($decoded) ? $decoded : ['raw' => $rawBody]], $meta];
        }

        if (!$framed['ok']) {
            return [[], $meta + ['error' => 'The RPC response body could not be unframed.']];
        }

        if ($framed['message'] === null) {
            return [[], $meta];
        }

        try {
            return [['proto' => $this->codec->decodeBinary($responseFields, $framed['message'])], $meta];
        } catch (RpcCodecException $e) {
            return [[], $meta + ['error' => $e->getMessage()]];
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function isJsonContentType(array $headers): bool
    {
        return str_contains(strtolower($headers['content-type'] ?? ''), 'json');
    }

    /**
     * @param  array<array-key, array<string>>  $headers
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        $flattened = [];
        foreach ($headers as $name => $values) {
            $first = ($values[array_key_first($values)] ?? '');

            $flattened[strtolower((string) $name)] = (string) $first;
        }

        return $flattened;
    }
}
