<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\IdempotencyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RateLimitPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RedirectPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;

/**
 * Applies `http.*` settings onto {@see HttpPolicy}.
 *
 * @internal
 */
final readonly class HttpPolicyBinder
{
    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
    ) {}

    public function apply(HttpPolicy $policy, string $path, mixed $value): HttpPolicy
    {
        $field = substr($path, strlen('http.'));
        $parts = explode('.', $field, 2);

        try {
            if ($parts[0] === 'strictValidation' && count($parts) === 1) {
                return $policy->withStrictValidation($this->parser->parseBool($value, $path));
            }

            if (count($parts) !== 2) {
                throw CliConfigException::unknownPolicyPath($path);
            }

            return match ($parts[0]) {
                'network' => $policy->withSafety($policy->safety->withNetwork($this->applyNetwork($policy->safety->network, $parts[1], $value, $path))),
                'transfer' => $policy->withSafety($policy->safety->withTransfer($this->applyTransfer($policy->safety->transfer, $parts[1], $value, $path))),
                'redirect' => $policy->withSafety($policy->safety->withRedirects($this->applyRedirect($policy->safety->redirects, $parts[1], $value, $path))),
                'rateLimit' => $policy->withRateLimit($this->applyRateLimit($policy->rateLimit, $parts[1], $value, $path)),
                'idempotency' => $policy->withIdempotency($this->applyIdempotency($policy->idempotency, $parts[1], $value, $path)),
                default => throw CliConfigException::unknownPolicyPath($path),
            };
        } catch (InvalidHttpPolicyException $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }
    }

    private function applyNetwork(NetworkPolicy $policy, string $field, mixed $value, string $path): NetworkPolicy
    {
        return match ($field) {
            'blockPrivateNetworks' => $policy->withBlockPrivateNetworks($this->parser->parseBool($value, $path)),
            'blockLinkLocal' => $policy->withBlockLinkLocal($this->parser->parseBool($value, $path)),
            'blockUnresolvable' => $policy->withBlockUnresolvable($this->parser->parseBool($value, $path)),
            'allowedSchemes' => $policy->withAllowedSchemes($this->parser->parseStringList($value, $path)),
            'allowedHosts' => $policy->withAllowedHosts($this->parser->parseStringList($value, $path)),
            'deniedHosts' => $policy->withDeniedHosts($this->parser->parseStringList($value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function applyTransfer(TransferPolicy $policy, string $field, mixed $value, string $path): TransferPolicy
    {
        return match ($field) {
            'maxResponseBytes' => $policy->withMaxResponseBytes($this->parser->parseInt($value, $path, 1)),
            'connectTimeout' => $policy->withConnectTimeout($this->parser->parseFloat($value, $path, true)),
            'timeout', 'totalTimeout' => $policy->withTotalTimeout($this->parser->parseFloat($value, $path, true)),
            'allowUnsafeClient' => $policy->withAllowUnsafeClient($this->parser->parseBool($value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function applyRedirect(RedirectPolicy $policy, string $field, mixed $value, string $path): RedirectPolicy
    {
        return match ($field) {
            'maxRedirects' => $policy->withMaxRedirects($this->parser->parseInt($value, $path, 0)),
            'allowDowngrade' => $policy->withAllowDowngrade($this->parser->parseBool($value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function applyRateLimit(RateLimitPolicy $policy, string $field, mixed $value, string $path): RateLimitPolicy
    {
        return match ($field) {
            'requestsPerSecond' => $policy->withRateLimit($this->parser->parseNullableFloat($value, $path, true), $policy->burst),
            'burst' => $policy->withRateLimit($policy->requestsPerSecond, $this->parser->parseInt($value, $path, 1)),
            'maxConcurrency', 'maxConcurrent' => $policy->withMaxConcurrent($this->parser->parseInt($value, $path, 1)),
            'scope' => $policy->withScope($this->parser->parseString($value, $path)),
            'failFast' => $policy->withFailFast($this->parser->parseBool($value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function applyIdempotency(IdempotencyPolicy $policy, string $field, mixed $value, string $path): IdempotencyPolicy
    {
        return match ($field) {
            'enabled' => $policy->withEnabled($this->parser->parseBool($value, $path)),
            'headerName' => $policy->withHeaderName($this->parser->parseString($value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }
}
