<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Registries;

use Alama\Arazzo\Contracts\Attributes\AsExpressionPlugin;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Expression\Criteria\Exceptions\RegistryInitializationException;
use ReflectionClass;

/**
 * Per-instance registry for expression evaluator plugins.
 *
 * Keyed by {@see ExpressionType} (via `#[AsExpressionPlugin]`) or plugin name;
 * last-registered wins when overriding a type. Auto-discovers
 * `#[AsExpressionPlugin]` classes declared in installed packages'
 * `composer.json` `extra.arazzo.plugins` directories.
 */
final class ExpressionEvaluatorRegistry
{
    /** @var array<string, ExpressionEvaluatorPluginInterface> */
    private array $plugins = [];

    /** @var list<ExpressionEvaluatorPluginInterface> */
    private array $explicitPlugins = [];

    private function __construct(?ExpressionInterface $expression)
    {
        if ($expression === null) {
            return;
        }

        foreach (PluginDiscovery::instantiate(AsExpressionPlugin::class, [$expression]) as $plugin) {
            if ($plugin instanceof ExpressionEvaluatorPluginInterface) {
                $this->register($plugin);
            }
        }
    }

    public static function create(?ExpressionInterface $expression = null): self
    {
        if ($expression === null) {
            throw RegistryInitializationException::missingExpression('ExpressionEvaluatorRegistry');
        }

        return new self($expression);
    }

    public function snapshot(): self
    {
        $copy = new self(null);
        $copy->plugins = $this->plugins;
        $copy->explicitPlugins = $this->explicitPlugins;

        return $copy;
    }

    public function withPlugin(ExpressionEvaluatorPluginInterface $plugin): self
    {
        $copy = $this->snapshot();
        $copy->explicitPlugins[] = $plugin;
        $copy->register($plugin);

        return $copy;
    }

    /** @return list<ExpressionEvaluatorPluginInterface> */
    public function explicitPlugins(): array
    {
        return $this->explicitPlugins;
    }

    public function register(ExpressionEvaluatorPluginInterface $plugin): void
    {
        $key = self::resolveKey($plugin);
        // Move to end so last-registered wins on resolution.
        unset($this->plugins[$key]);
        $this->plugins[$key] = $plugin;
    }

    public function resolve(Expression $expression): ?ExpressionEvaluatorPluginInterface
    {
        foreach (array_reverse($this->plugins) as $plugin) {
            if ($plugin->supports($expression)) {
                return $plugin;
            }
        }

        return null;
    }

    /** @return list<ExpressionEvaluatorPluginInterface> */
    public function all(): array
    {
        return array_values(array_reverse($this->plugins));
    }

    private static function resolveKey(ExpressionEvaluatorPluginInterface $plugin): string
    {
        $attrs = (new ReflectionClass($plugin))->getAttributes(AsExpressionPlugin::class);
        if ($attrs !== []) {
            /** @var AsExpressionPlugin $attr */
            $attr = $attrs[0]->newInstance();

            return 'type:'.$attr->type->value;
        }

        return 'name:'.$plugin->name();
    }
}
