# php-arazzo/arazzo-engine

Arazzo workflow engine: step state machine and workflow transition logic.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-engine` owns the **step-level lifecycle**: mapping `(StepState, outcome)` pairs to the next `StepState` plus enter-handlers, plus the immutable retry/backoff policy that governs step execution budgets. It is the deterministic core the runner drives.

---

## Installation

```bash
composer require php-arazzo/arazzo-engine
```

---

## Quickstart

Drive the step state machine directly:

```php
use Alama\Arazzo\Engine\StepStateMachineEngine;
use Alama\Arazzo\Contracts\Spec\Enum\StepState;

$engine = new StepStateMachineEngine();

// Transition a step from Pending to ExecutingRequest once guards pass.
$transition = $engine->fire(StepState::Pending, $step, $document, $state);
```

Configure the immutable retry policy:

```php
use Alama\Arazzo\Runtime\Policy\RetryPolicy;

$policy = RetryPolicy::default()
    ->withMaxAttempts(5)
    ->withBackoffMultiplier(2.0);

$delay = $policy->calculateDelay($retryAction, $step, $context, $upcomingAttempt);
$exhausted = $policy->isExhausted($attemptsSoFar, $limit);
```

---

## Features & Usage

### 1. Step state machine (`StepStateMachineEngine`)

`fire()` maps the current `StepState` (Pending, ExecutingRequest, EvaluatingCriteria, AwaitingActorInput, ActorInputReceived, or a terminal state) to a `StepTransition` carrying the next state and an enter-handler. `cancel()` and `timeout()` close out non-terminal steps via their `onCancel` / `onTimeout` failure-action lists. `resolveTimeoutSeconds(Step)` parses ISO 8601 durations and integer millisecond timeouts into seconds.

### 2. Retry & backoff policy (`RetryPolicy`)

Immutable, `maxAttempts`-bounded retry ceiling with `ExponentialBackoffCalculator` and `Retry-After` HTTP-date resolution against a PSR-20 clock. `withMaxAttempts()`, `withBackoffMultiplier()`, `withCalculator()`, and `withClock()` return new instances (immutable).

### 3. Engine contracts

`WorkflowEngineInterface` is the public port the runner programs against. Exceptions live under `Alama\Arazzo\Engine\Exceptions\` (`EngineException`, `InvalidRetryPolicyException`, `LockException`, `StateStoreException`, `TelemetrySetupException`, …).

---

## Architecture Guarantees

- **Zero framework coupling**: no framework, DI container, queue, or transport imports.
- **PHP 8.4+**: `final readonly` policies and DTOs throughout.
- **Deterministic**: the state machine is a pure match table over `(StepState, outcome)` — no side effects inside `fire()` except the returned enter-handler.

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
