<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Policy;

use Alama\Arazzo\Sources\Exceptions\InvalidFetchPolicyException;
use Alama\Arazzo\Sources\Resolver\Fetchers\SourceIpNetworkMatcher;
use ReflectionClass;

/**
 * Immutable policy controlling source fetching limits, timeouts, allowed URI
 * schemes, SSRF host/network filtering, redirect bounds, and reachability
 * behavior during normalization.
 */
final readonly class FetchPolicy
{
    public const float DEFAULT_CONNECT_TIMEOUT = 2.0;

    public const float DEFAULT_TIMEOUT = 5.0;

    public const int DEFAULT_MAX_BYTES = 5_242_880; // 5 MiB

    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = ['http', 'https', 'file'];

    public const bool DEFAULT_STRICT_REACHABILITY = false;

    public const int DEFAULT_MAX_REDIRECTS = 5;

    public const bool DEFAULT_BLOCK_PRIVATE_NETWORKS = true;

    /** @var list<string> */
    public array $allowedSchemes;

    public int $maxRedirects;

    public bool $blockPrivateNetworks;

    /** @var list<string> */
    public array $allowedHosts;

    /** @var list<string> */
    public array $deniedHosts;

    /**
     * @param  list<string>  $allowedSchemes
     */
    public function __construct(
        public float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        public float $timeout = self::DEFAULT_TIMEOUT,
        public int $maxBytes = self::DEFAULT_MAX_BYTES,
        array $allowedSchemes = self::DEFAULT_ALLOWED_SCHEMES,
        public bool $strictReachability = self::DEFAULT_STRICT_REACHABILITY,
    ) {
        self::assertConnectTimeout($connectTimeout);
        self::assertTimeout($timeout);
        self::assertMaxBytes($maxBytes);

        $this->allowedSchemes = self::normalizeSchemes($allowedSchemes);
        $this->maxRedirects = self::DEFAULT_MAX_REDIRECTS;
        $this->blockPrivateNetworks = self::DEFAULT_BLOCK_PRIVATE_NETWORKS;
        $this->allowedHosts = [];
        $this->deniedHosts = [];
    }

    public static function default(): self
    {
        return new self();
    }

    public function withConnectTimeout(float $seconds): self
    {
        self::assertConnectTimeout($seconds);

        return $this->copyWith('connectTimeout', $seconds);
    }

    public function withTimeout(float $seconds): self
    {
        self::assertTimeout($seconds);

        return $this->copyWith('timeout', $seconds);
    }

    public function withMaxBytes(int $maxBytes): self
    {
        self::assertMaxBytes($maxBytes);

        return $this->copyWith('maxBytes', $maxBytes);
    }

    /**
     * @param  list<string>  $schemes
     */
    public function withAllowedSchemes(array $schemes): self
    {
        return $this->copyWith('allowedSchemes', self::normalizeSchemes($schemes));
    }

    public function withStrictReachability(bool $strict = true): self
    {
        return $this->copyWith('strictReachability', $strict);
    }

    public function withMaxRedirects(int $maxRedirects): self
    {
        if ($maxRedirects < 0) {
            throw InvalidFetchPolicyException::negativeMaxRedirects();
        }

        return $this->copyWith('maxRedirects', $maxRedirects);
    }

    public function withBlockPrivateNetworks(bool $block = true): self
    {
        return $this->copyWith('blockPrivateNetworks', $block);
    }

    /**
     * @param  list<string>  $hosts
     */
    public function withAllowedHosts(array $hosts): self
    {
        return $this->copyWith('allowedHosts', self::normalizeHosts($hosts));
    }

    /**
     * @param  list<string>  $hosts
     */
    public function withDeniedHosts(array $hosts): self
    {
        return $this->copyWith('deniedHosts', self::normalizeHosts($hosts));
    }

    public function allowsScheme(string $scheme): bool
    {
        return in_array(strtolower($scheme), $this->allowedSchemes, true);
    }

    private function copyWith(string $property, mixed $value): self
    {
        $reflection = new ReflectionClass(self::class);
        $copy = $reflection->newInstanceWithoutConstructor();
        foreach ($reflection->getProperties() as $prop) {
            $prop->setValue($copy, $prop->getName() === $property ? $value : $prop->getValue($this));
        }

        return $copy;
    }

    private static function assertConnectTimeout(float $seconds): void
    {
        if ($seconds <= 0.0) {
            throw InvalidFetchPolicyException::nonPositiveConnectTimeout();
        }
    }

    private static function assertTimeout(float $seconds): void
    {
        if ($seconds <= 0.0) {
            throw InvalidFetchPolicyException::nonPositiveTimeout();
        }
    }

    private static function assertMaxBytes(int $maxBytes): void
    {
        if ($maxBytes < 1) {
            throw InvalidFetchPolicyException::nonPositiveMaxBytes();
        }
    }

    /**
     * @param  list<string>  $schemes
     * @return list<string>
     */
    private static function normalizeSchemes(array $schemes): array
    {
        return array_values(array_unique(array_map(
            static fn (string $scheme): string => strtolower($scheme),
            $schemes,
        )));
    }

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    private static function normalizeHosts(array $hosts): array
    {
        $normalized = [];
        foreach ($hosts as $host) {
            $clean = SourceIpNetworkMatcher::normalizeHost($host);
            if ($clean !== '' && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }
}
