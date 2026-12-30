# php-arazzo/arazzo-engine

Arazzo workflow engine: step state machine and workflow transition logic.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-engine` owns the **step-level lifecycle**: mapping `(StepState, outcome)` pairs to the next `StepState`, plus the immutable retry/backoff policy that governs step execution budgets. The step state machine itself is internal machinery driven by `arazzo-runner`; the public surface you configure is the retry policy.

---

## Installation

```bash
composer require php-arazzo/arazzo-engine
```

---

## Quickstart

Configure the immutable retry policy:

```php
use Alama\Arazzo\Contracts\Spec\Enum\StepState;
use Alama\Arazzo\Engine\Data\StepTransition;
use Alama\Arazzo\Runtime\Policy\RetryPolicy;

$policy = RetryPolicy::default()
    ->withMaxAttempts(5)
    ->withBackoffMultiplier(2.0);

$delay = $policy->calculateDelay($retryAction, $step, $context, $upcomingAttempt);
$exhausted = $policy->isExhausted($attemptsSoFar, $limit);

// The engine drives step transitions internally; a transition carries
// `from`, `to`, `reason`, `type` (StepTransitionType), and any failure
// `actions` (list of FailureAction|Reusable).
$transition = StepTransition::enter(StepState::Pending, StepState::ExecutingRequest, 'guards pass');
```

---

## Features & Usage

### 1. Step state machine

`StepStateMachineEngine` (internal) maps the current `StepState` (Pending, ExecutingRequest, EvaluatingCriteria, AwaitingActorInput, ActorInputReceived, or a terminal state) to a `StepTransition` carrying the next `StepState`, a `reason`, a `StepTransitionType`, and any failure `actions`. `cancel()` and `timeout()` close out non-terminal steps via their `onCancel` / `onTimeout` failure-action lists. `resolveTimeoutSeconds(Step)` is a `static` method parsing ISO 8601 durations and integer millisecond timeouts into seconds.

### 2. Retry & backoff policy (`RetryPolicy`)

Immutable, `maxAttempts`-bounded retry ceiling with `Retry-After` HTTP-date resolution against a PSR-20 clock. `withMaxAttempts()`, `withBackoffMultiplier()`, `withCalculator()`, and `withClock()` return new instances (immutable).

### 3. Engine contracts

Exceptions live under `Alama\Arazzo\Engine\Exceptions\` (`EngineException`, `InvalidRetryPolicyException`).

---

## Architecture Guarantees

- **Zero framework coupling**: no framework, DI container, or queue imports.
- **PHP 8.4+**: `final readonly` policies and DTOs throughout.
- **Deterministic**: the state machine is a pure match table over `(StepState, outcome)` — no side effects inside `fire()` except the returned `StepTransition`.

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
