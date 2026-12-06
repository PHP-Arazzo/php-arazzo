<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Plugins\Selector;

use Alama\Arazzo\Contracts\Attributes\AsSelectorPlugin;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Interfaces\SelectorMatchPluginInterface;
use Alama\Arazzo\Expression\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Expression\JsonPath\Rfc9535Engine;
use Alama\Arazzo\Expression\JsonPathEvaluator;

/**
 * JSONPath selector plugin. Delegates to {@see JsonPathEvaluator}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface.
 */
#[AsSelectorPlugin(ExpressionType::JsonPath)]
final class JsonPathSelectorPlugin implements SelectorMatchPluginInterface, SelectorPluginInterface
{
    private ?Rfc9535Engine $matchEngine = null;

    public function __construct(private JsonPathEvaluator $evaluator = new JsonPathEvaluator()) {}

    public function supports(ExpressionType $type): bool
    {
        return $type === ExpressionType::JsonPath;
    }

    /**
     * @param  mixed  $rootValue  array or object
     * @param  array<string, string>|null  $namespaces  ignored for JSONPath
     */
    public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
    {
        $this->assertSupportedVersion($version);

        if (!is_array($rootValue) && !is_object($rootValue)) {
            return null;
        }

        return $this->evaluator->evaluate($expression, $rootValue);
    }

    public function matches(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): bool
    {
        $this->assertSupportedVersion($version);

        if (!is_array($rootValue) && !is_object($rootValue)) {
            return false;
        }

        $this->matchEngine ??= new Rfc9535Engine($this->evaluator->budget());
        $nodes = $this->matchEngine->find($expression, $rootValue);

        return is_array($nodes) && $nodes !== [];
    }

    public function supportedVersions(): array
    {
        return $this->evaluator->supportedVersions();
    }

    private function assertSupportedVersion(?string $version): void
    {
        if ($version !== null && !in_array($version, $this->supportedVersions(), true)) {
            throw SelectorEvaluationException::unsupportedJsonPathVersion($version, $this->supportedVersions());
        }
    }
}
