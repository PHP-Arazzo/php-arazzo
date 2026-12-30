# php-arazzo/arazzo-expression

Arazzo runtime expressions (JSON Pointer, JSONPath, XPath selectors) and Criteria evaluation: conditions, interpolation, payload replacement.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-expression` is the unified expression layer: parsing `{$...}` runtime expressions, resolving `ExpressionReference`s, interpolating templates, evaluating JSONPath / XPath / JSON Pointer selectors, evaluating `successCriteria`, and replacing `{$...}` placeholders in step payloads — all through one facade, `Expression::make()`.

---

## Installation

```bash
composer require php-arazzo/arazzo-expression
```

---

## Quickstart

```php
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;

$expression = Expression::make();

// 1. Parse an Arazzo runtime expression (null = no syntax error)
$syntaxError = $expression->parseExpression('$inputs.name');

// 2. Extract `{$...}` placeholder names from a template
$placeholders = $expression->extract('Hello, {$inputs.name}!');

// 3. JSONPath selector against data
$data = ['items' => [['id' => 1], ['id' => 2]]];
$ids = $expression->jsonPath('$.items[*].id', $data); // [1, 2]

// 4. XPath against an XML document
$xml = $expression->xpath('/catalog/book/title', $domDocument);

// 5. Evaluate success criteria for a step
$ok = $expression->evaluateSuccessCriteria($step, $context, $document);
```

---

## Features & Usage

### 1. Runtime expressions & interpolation

`Expression::make()` parses `{$inputs.*}`, `{$outputs.*}`, `{$steps.*}`, `{$workflows.*}`, `{$sourceDescriptions.*}`, `{$components.*}`, `{$request.*}`, `{$response.*}`, `{$message.*}`, `{$url}`, `{$method}`, `{$statusCode}`, and `{$self}`. Use `extract()` to list placeholders, `interpolateTemplate()` / `interpolate()` to resolve them, and `test()` to check whether a string is a syntactically valid runtime expression.

### 2. Selectors (JSONPath, XPath, JSON Pointer)

`jsonPath($expression, $data)` (RFC 9535 engine), `xpath($expression, $data)`, and `jsonPointer($data, $pointer)` evaluate selectors against step responses. `supportedSelectorVersions(ExpressionType::JsonPath)` lists the selector versions a plugin supports.

### 3. Criteria evaluation

`evaluateCriteria($criteria, $step, $context, $document)` returns a `CriterionResultCollection`; `evaluateSuccessCriteria($step, $context, $document)` returns a boolean. Pluggable via `CriterionEvaluatorPluginInterface` and `#[AsCriterionPlugin]`.

### 4. Payload replacement

`replacePayload($step, $body, $resolveValue, $context)` applies the step's declared `io->requestBody->replacements` (JSON Pointer / JSONPath / XPath selector targets) to `$body`, using `$resolveValue` to compute each replacement value.

### 5. Plugins

Register custom expression, selector, and criterion evaluators via `withExpressionPlugin()`, `withSelectorPlugin()`, `withCriterionPlugin()` — or declaratively with `#[AsExpressionPlugin]`, `#[AsSelectorPlugin]`, `#[AsCriterionPlugin]` in `extra.arazzo.plugins`.

---

## Architecture Guarantees

- **Zero framework coupling**: no framework, PSR container, or vendor AST dependencies.
- **PHP 8.4+**: `final readonly` facade, enum-typed `ExpressionType`, immutable DTOs.
- **Unified entry point**: one `Expression` facade for parsing, evaluation, selectors, criteria, interpolation, and payload replacement.

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
