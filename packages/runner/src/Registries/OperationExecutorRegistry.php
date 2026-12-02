<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Registries;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;

/**
 * Per-instance registry of operation executor plugins.
 *
 * Dispatch order is deterministic and open to third-party protocols:
 * 1. Runner-intrinsic sub-workflow executor (when set via {@see setSubWorkflow()}).
 * 2. Specific protocol executors (`isFallback() === false`), keyed by open
 *    {@see OperationExecutorPluginInterface::protocol()} string (last-registered wins).
 * 3. Fallback protocol executors (`isFallback() === true`, e.g. generic HTTP),
 *    keyed by `protocol()` (last-registered wins).
 */
final class OperationExecutorRegistry
{
    private ?OperationExecutorPluginInterface $subWorkflow = null;

    /** @var array<string, OperationExecutorPluginInterface> */
    private array $specific = [];

    /** @var array<string, OperationExecutorPluginInterface> */
    private array $fallback = [];

    private function __construct() {}

    public static function create(): self
    {
        return new self();
    }

    public function setSubWorkflow(OperationExecutorPluginInterface $executor): void
    {
        $this->subWorkflow = $executor;
    }

    public function register(OperationExecutorPluginInterface $plugin): void
    {
        $key = $plugin->protocol();
        unset($this->specific[$key], $this->fallback[$key]);

        if ($plugin->isFallback()) {
            $this->fallback[$key] = $plugin;

            return;
        }

        $this->specific[$key] = $plugin;
    }

    /**
     * Resolve the highest-precedence executor supporting the step, optionally
     * layering per-instance overrides without mutating this registry.
     *
     * @param  list<OperationExecutorPluginInterface>  $overrides
     */
    public function resolve(Step $step, ArazzoDocument $document, array $overrides = []): ?OperationExecutorPluginInterface
    {
        foreach ($this->ordered($overrides) as $plugin) {
            if ($plugin->supports($step, $document)) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Return all executors in canonical dispatch order, optionally layered with
     * per-instance overrides.
     *
     * @param  list<OperationExecutorPluginInterface>  $overrides
     * @return list<OperationExecutorPluginInterface>
     */
    public function all(array $overrides = []): array
    {
        return $this->ordered($overrides);
    }

    /**
     * Return an isolated snapshot copy of this registry for per-graph wiring.
     *
     * @param  list<OperationExecutorPluginInterface>  $overrides
     */
    public function snapshot(array $overrides = []): self
    {
        $copy = new self();
        $copy->subWorkflow = $this->subWorkflow;
        $copy->specific = $this->specific;
        $copy->fallback = $this->fallback;

        foreach ($overrides as $plugin) {
            $copy->register($plugin);
        }

        return $copy;
    }

    /**
     * @param  list<OperationExecutorPluginInterface>  $overrides
     * @return list<OperationExecutorPluginInterface>
     */
    private function ordered(array $overrides = []): array
    {
        $registry = $overrides === [] ? $this : $this->snapshot($overrides);
        $ordered = [];

        if ($registry->subWorkflow !== null) {
            $ordered[] = $registry->subWorkflow;
        }

        foreach (array_reverse($registry->specific) as $plugin) {
            $ordered[] = $plugin;
        }

        foreach (array_reverse($registry->fallback) as $plugin) {
            $ordered[] = $plugin;
        }

        return $ordered;
    }
}
