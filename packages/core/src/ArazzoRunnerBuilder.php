<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\AsyncRunnerInterface;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\RunnerInterface;

/**
 * Assembles configured {@see RunnerInterface} and {@see AsyncRunnerInterface}
 * instances exclusively through their public facade APIs.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class ArazzoRunnerBuilder
{
    public static function buildRunner(
        DocumentInterface $document,
        ExpressionInterface $expression,
        ProtocolBindings $bindings,
        ObservabilityContext $observability,
    ): RunnerInterface {
        return self::configure(new Runner($document, $expression), $bindings, $observability);
    }

    public static function buildAsyncRunner(
        DocumentInterface $document,
        ExpressionInterface $expression,
        ProtocolBindings $bindings,
        ObservabilityContext $observability,
    ): AsyncRunnerInterface {
        return self::configure(new AsyncRunner($document, $expression), $bindings, $observability);
    }

    /**
     * @template T of RunnerInterface|AsyncRunnerInterface
     *
     * @param  T  $runner
     * @return T
     */
    private static function configure(
        RunnerInterface|AsyncRunnerInterface $runner,
        ProtocolBindings $bindings,
        ObservabilityContext $observability,
    ): RunnerInterface|AsyncRunnerInterface {
        foreach ($bindings->executors as $executor) {
            $runner = $runner->withExecutor($executor);
        }

        foreach ($bindings->resolvers as $resolver) {
            $runner = $runner->withOperationResolver($resolver);
        }

        if ($observability->logger !== null) {
            $runner = $runner->withLogger($observability->logger);
        }

        if ($observability->tracer !== null) {
            $runner = $runner->withTracer($observability->tracer);
        }

        if ($observability->dispatcher !== null) {
            $runner = $runner->withEventDispatcher($observability->dispatcher);
        }

        if ($observability->clock !== null) {
            $runner = $runner->withClock($observability->clock);
        }

        return $runner;
    }
}
