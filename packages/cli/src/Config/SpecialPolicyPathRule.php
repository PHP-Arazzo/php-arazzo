<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;

/**
 * Handles the non-unary mutator paths:
 * - `validation.severity.<ruleCode>` (`withSeverity`)
 * - `http.rateLimit.requestsPerSecond|burst` (`withRateLimit`)
 * - `sources.<sourceName>.<field|headers.<name>>` (`withHeader` / {@see SourcePolicy})
 *
 * @internal
 */
final readonly class SpecialPolicyPathRule implements PolicyPathRule
{
    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
        private PolicyObjectBinder $objectBinder = new PolicyObjectBinder(),
        private CliConfigNodeRouter $router = new CliConfigNodeRouter(),
    ) {}

    public function apply(CliConfig $config, string $path, mixed $value): ?CliConfig
    {
        if (str_starts_with($path, 'validation.severity.')) {
            return $this->applySeverity($config, substr($path, strlen('validation.severity.')), $value, $path);
        }

        if ($path === 'http.rateLimit.requestsPerSecond' || $path === 'http.rateLimit.burst') {
            return $this->applyRateLimitKnob($config, substr($path, strlen('http.rateLimit.')), $value, $path);
        }

        if (str_starts_with($path, 'sources.')) {
            return $this->applySourcePath($config, substr($path, strlen('sources.')), $value, $path);
        }

        return null;
    }

    public function isListPath(string $path): bool
    {
        return false;
    }

    public function knownPaths(): array
    {
        return [
            'http.rateLimit.requestsPerSecond',
            'http.rateLimit.burst',
        ];
    }

    private function applySeverity(CliConfig $config, string $ruleCode, mixed $value, string $path): CliConfig
    {
        if ($ruleCode === '') {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $severity = $this->parser->parseSeverity($value, $path);

        return $config->withDocument(
            $config->document->withValidation($config->document->validation->withSeverity($ruleCode, $severity)),
        );
    }

    private function applyRateLimitKnob(CliConfig $config, string $field, mixed $value, string $path): CliConfig
    {
        $rateLimit = $config->runtime->http->rateLimit;

        try {
            $updated = $field === 'requestsPerSecond'
                ? $rateLimit->withRateLimit($this->parser->parseNullableFloat($value, $path, true), $rateLimit->burst)
                : $rateLimit->withRateLimit($rateLimit->requestsPerSecond, $this->parser->parseInt($value, $path, 1));
        } catch (InvalidHttpPolicyException $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }

        return $this->router->set($config, 'http.rateLimit', $updated);
    }

    private function applySourcePath(CliConfig $config, string $rest, mixed $value, string $path): CliConfig
    {
        $parts = explode('.', $rest, 2);
        $sourceName = $parts[0];
        $field = $parts[1] ?? '';

        if ($sourceName === '' || $field === '') {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $source = $config->runtime->sources[$sourceName] ?? SourcePolicy::default();

        if (str_starts_with($field, 'headers.')) {
            $header = substr($field, strlen('headers.'));
            if ($header === '') {
                throw CliConfigException::unknownPolicyPath($path);
            }

            return $config->withRuntime($config->runtime->withSource(
                $sourceName,
                $source->withHeader($header, $this->parser->parseString($value, $path)),
            ));
        }

        $method = 'with'.ucfirst($field);
        if (!$this->objectBinder->supportsWither($source, $method)) {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $updated = $this->objectBinder->apply($source, $method, $value, $path);
        assert($updated instanceof SourcePolicy);

        return $config->withRuntime($config->runtime->withSource($sourceName, $updated));
    }
}
