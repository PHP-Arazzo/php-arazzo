# Domain Context Map

## Package Topology (alama/arazzo-core split)

The monorepo has been split into 7 focused packages with clear layering boundaries:

### `alama/arazzo-contracts`

- **Purpose**: Core data models, DTOs, spec expression grammar/AST, and shared interfaces
- **Key contents**: Spec DTOs (`Expression`, `Step`, `Workflow`, `RawDocument`), Spec Expression Grammar (`Lexer`,
  `Parser`, `ExpressionAst`, `Token`), Dependency Graph, State DTOs (`WorkflowContext`, `ExecutionResult`), Implicit
  Dependencies, Shared contracts
- **Layer**: Foundation — depends on nothing; no other `Alama\Arazzo` packages

### `php-arazzo/arazzo-expression`

- **Purpose**: Arazzo runtime expression parsing/evaluation, selectors (JSONPath, XPath, JSON Pointer), and Arazzo criteria evaluation
- **Key contents**: `ExpressionInterface` + `Expression` (unified facade for expression parsing, AST, reference inspection, JSONPath/XPath/JSON Pointer selectors, criteria evaluation, condition language, string interpolation, payload replacement)
- **Layer**: Expression — depends on `contracts` + `psr/event-dispatcher` + jsonpath; `Criteria\` consumes `ExpressionInterface` only (see ADR-019)

### `alama/arazzo-document`

- **Purpose**: Arazzo document loading, parsing, validation, and preflight
- **Key contents**: `DocumentInterface` + `Document` (self-contained: Loader → Parser → Validator → PreflightValidator),
  `DocumentSymbols`, `RuleSet::default()`, `SourceRegistry`, `DefaultSourceResolver`, `OpenApiOperationResolver`,
  `OpenApiVersionDetector`, `OpenApi30Normalizer`, `OpenApi31Normalizer`
- **Layer**: Document — depends on `contracts` + cebe json-schema + symfony/yaml + psr/log +
  psr/event-dispatcher (expression validation rules live in `expression` and are auto-discovered via `extra.arazzo.plugins`)

### `alama/arazzo-runner`

- **Purpose**: Workflow execution engine
- **Key contents**: `RunnerFacadeInterface` + `RunnerFacade` (adapter-driven facade: `run()` & `resume()`),
  `ExecutionGraphFactory`, `WorkflowExecutor`, `StepExecutor`, `WorkflowEngine`, `StepExecutionWorker`,
  `PreflightValidator`, `OpenApiOperationResolver`
- **Layer**: Runner — depends on `contracts` + `document` + `expression` + guzzle + otel + psr; facade `RunnerFacade`
  hides the full execution graph behind external adapters

### `php-arazzo/arazzo-cli`

- **Purpose**: Command-line tool and terminal entry point for running and inspecting Arazzo workflows
- **Key contents**: `bin/arazzo` executable, `Application`, `RunCommand`, `ValidateCommand`, `ListWorkflowsCommand`, `ExplainCommand`, `RenderCommand`
- **Layer**: CLI — depends on `runner`, `document`, `sources`, and `protocol-http`; thin adapter layer for CLI usage

### `alama/laravel-arazzo`

- **Purpose**: Laravel integration package
- **Key contents**: Facade bindings (`ExpressionInterface → Expression`, `DocumentInterface → Document`,
  `RunnerFacadeInterface → RunnerFacade`), `ExecutionBindings` (registers external framework adapters into
  `RunnerFacade`), `PersistenceBindings`, `HttpBindings`, `EventBindings`
- **Layer**: Laravel — depends on all core packages; binds each `*Interface` to its concrete facade and passes Laravel
  adapters

## Layering Order (diamond foundation)

```
                   ┌────────────────────────┐
                   │    arazzo-contracts    │
                   │    Spec DTOs & Grammar │
                   └───────────▲────────────┘
                               │
                ┌──────────────┴──────────────┐
                │                             │
     ┌──────────┴─────────┐        ┌──────────┴──────────┐
     │   arazzo-document  │        │  arazzo-expression  │
     │  Parsing, Validation│       │ Syntax, Selectors & │
     │    (Static Domain) │        │  Criteria Engine    │
     └──────────▲─────────┘        └──────────▲──────────┘
                │                             │
                └──────────────┬──────────────┘
                               │
                    ┌──────────┴──────────┐
                    │     arazzo-runner   │
                    │  Execution Engine   │
                    └──────────▲──────────┘
                               │
                     ┌─────────┴─────────┐
                     │                   │
              ┌──────┴──────┐     ┌──────┴──────┐
              │ arazzo-cli  │     │laravel-arazzo│
              └─────────────┘     └─────────────┘
```

## Facade Seams

Each package exposes a single entry-point interface that hides its internal graph:

| Package       | Interface                                                    | Facade                                              | What it hides                                                                      |
|---------------|--------------------------------------------------------------|-----------------------------------------------------|------------------------------------------------------------------------------------|
| `expression`  | `Alama\Arazzo\Expression\ExpressionInterface`          | `Alama\Arazzo\Expression\Expression`          | Lexer, Parser, AST, selectors, condition language, criteria evaluators, string interpolation, payload replacement |
| `document`    | `Alama\Arazzo\Document\DocumentInterface`              | `Alama\Arazzo\Document\Document`              | Loader, Parser, Validator, DocumentSymbols, PreflightValidator, RuleSet |
| `runner`      | `Alama\Arazzo\Runner\RunnerFacadeInterface`            | `Alama\Arazzo\Runner\RunnerFacade`            | WorkflowExecutor, StepExecutor, WorkflowEngine, State Machine, Protocol, Async Workers |

Cross-package edges must point only at `*Interface` entry points; never another package's concrete Facade.

## Glossary

- **Expression Evaluator**: The low-level module that parses and resolves an Arazzo Expression string against the
  current Workflow Context (via `ExpressionEvaluator`).
- **Request Compiler**: The module that takes an Arazzo Step and evaluates its inputs to produce a concrete HTTP
  Request (via `DefaultOpenApiExecutor` + PSR-7 client).
- **Output Extractor**: The module that processes an HTTP Response and extracts values into the Workflow Context based
  on the Step's output definitions (via `StepOutputExtractor` + `ExpressionResolver`).
- **Criteria Evaluator**: The module that evaluates Success Criteria expressions for a Step to determine if the
  execution succeeded (via `CriteriaEvaluator`).
- **Schema Validator**: The module that validates an HTTP Response body against an expected OpenAPI schema (via
  `ResponseSchemaValidator`).
- **Preflight Validator**: The module that audits a document/workflow before execution to ensure no side effects (via
  `PreflightValidator` with `SourceRegistry` + `OpenApiOperationResolver` + `DomXpathEvaluator`).
- **Workflow Engine**: The module that orchestrates step execution, retry logic, and state management (via
  `WorkflowEngine` wrapping `ExpressionResolver`).
- **Step Executor**: The module that executes a single Step against a Workflow Context (via `StepExecutor` wrapping
  `DefaultOpenApiExecutor` + `ExpressionResolver` + `OpenApiOperationResolver`).
- **Source Registry**: The module that resolves source URLs (http/https/file) through fetcher implementations (
  `HttpFetcher`, `LocalFetcher`).
- **OpenApiOperationResolver**: The module that resolves operation details from an OpenAPI document (via
  `OpenApiDocumentLoader` + `OpenApiVersionDetector` + `OpenApi30Normalizer` + `OpenApi31Normalizer`).
- **DocumentSymbols**: An internal index of workflow IDs, step IDs, outputs, sources, and component keys built from
  `ArazzoDocument` solely for document validation rules.
- **RunnerFacade**: The authoritative adapter-driven entry point for workflow execution, accepting external adapters (
  HTTP client, queue, state store, logger) and exposing `run()` and `resume()` returning typed `ExecutionResult`.
