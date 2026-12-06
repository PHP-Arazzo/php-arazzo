<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Registries;

use Alama\Arazzo\Contracts\Attributes\AsCriterionPlugin;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Expression\Criteria\Exceptions\RegistryInitializationException;
use Alama\Arazzo\Expression\Internal\SelectorMatcher;
use ReflectionClass;

/**
 * Per-instance registry for criterion evaluator plugins.
 *
 * Keyed by {@see CriterionType} (via `#[AsCriterionPlugin]`) or plugin name;
 * last-registered wins when overriding a type. Auto-discovers
 * `#[AsCriterionPlugin]` classes declared in installed packages'
 * `composer.json` `extra.arazzo.plugins` directories.
 */
final class CriterionEvaluatorRegistry
{
    /** @var array<string, CriterionEvaluatorPluginInterface> */
    private array $plugins = [];

    /** @var list<CriterionEvaluatorPluginInterface> */
    private array $explicitPlugins = [];

    private function __construct(
        ?ExpressionInterface $expression,
        ?SelectorMatcher $selectorMatcher = null,
    ) {
        if ($expression === null) {
            return;
        }

        $services = $selectorMatcher !== null ? [$expression, $selectorMatcher] : [$expression];
        foreach (PluginDiscovery::instantiate(AsCriterionPlugin::class, $services) as $plugin) {
            if ($plugin instanceof CriterionEvaluatorPluginInterface) {
                $this->register($plugin);
            }
        }
    }

    public static function make(
        ?ExpressionInterface $expression = null,
        ?SelectorMatcher $selectorMatcher = null,
    ): self {
        if ($expression === null) {
            throw RegistryInitializationException::missingExpression('CriterionEvaluatorRegistry');
        }

        return new self($expression, $selectorMatcher);
    }

    public function snapshot(): self
    {
        $copy = new self(null);
        $copy->plugins = $this->plugins;
        $copy->explicitPlugins = $this->explicitPlugins;

        return $copy;
    }

    public function withPlugin(CriterionEvaluatorPluginInterface $plugin): self
    {
        $copy = $this->snapshot();
        $copy->explicitPlugins[] = $plugin;
        $copy->register($plugin);

        return $copy;
    }

    /** @return list<CriterionEvaluatorPluginInterface> */
    public function explicitPlugins(): array
    {
        return $this->explicitPlugins;
    }

    public function register(CriterionEvaluatorPluginInterface $plugin): void
    {
        $key = self::resolveKey($plugin);
        // Move to end so last-registered wins on resolution.
        unset($this->plugins[$key]);
        $this->plugins[$key] = $plugin;
    }

    public function resolve(CriterionType|SuccessCriterion $criterion): ?CriterionEvaluatorPluginInterface
    {
        foreach (array_reverse($this->plugins) as $plugin) {
            if ($plugin->supports($criterion)) {
                return $plugin;
            }
        }

        return null;
    }

    /** @return list<CriterionEvaluatorPluginInterface> */
    public function all(): array
    {
        return array_values(array_reverse($this->plugins));
    }

    private static function resolveKey(CriterionEvaluatorPluginInterface $plugin): string
    {
        $attrs = (new ReflectionClass($plugin))->getAttributes(AsCriterionPlugin::class);
        if ($attrs !== []) {
            /** @var AsCriterionPlugin $attr */
            $attr = $attrs[0]->newInstance();

            return 'type:'.$attr->type->value;
        }

        return 'name:'.$plugin->name();
    }
}
