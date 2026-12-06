<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Criteria;

use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Criteria\CriteriaEvaluator;
use Alama\Arazzo\Expression\Criteria\Enum\CriterionOutcome;
use Alama\Arazzo\Expression\Criteria\Enum\CriterionReason;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Expression\Plugins\Selector\XpathSelectorPlugin;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;
use Alama\Arazzo\Expression\Xpath\XpathEvaluator;

/**
 * @param  list<SuccessCriterion>  $criteria
 */
function criteriaStep(array $criteria): Step
{
    return StepFactory::http('s1', null, new StepFlow(), new StepIo(successCriteria: $criteria), operationId: 'op');
}

function criteriaContext(mixed $body): WorkflowContext
{
    return (new WorkflowContext('wf1'))->withStepResponse('s1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => $body,
    ]);
}

it('passes jsonpath criteria matching falsy values on both plugin and built-in paths', function (mixed $value): void {
    $criterion = new SuccessCriterion('$response.body', '$.target', CriterionType::JsonPath);
    $step = criteriaStep([$criterion]);
    $context = criteriaContext(['target' => $value]);

    $pluginEngine = Expression::create();
    $builtInEngine = new CriteriaEvaluator($pluginEngine);

    $pluginResult = $pluginEngine->evaluateCriteria([$criterion], $step, $context)->results[0];
    $builtInResult = $builtInEngine->evaluateCriteria([$criterion], $step, $context)->results[0];

    expect($pluginResult->outcome)->toBe(CriterionOutcome::Passed)
        ->and($pluginResult->reason)->toBe(CriterionReason::Evaluated)
        ->and($builtInResult->outcome)->toBe(CriterionOutcome::Passed)
        ->and($builtInResult->reason)->toBe(CriterionReason::Evaluated);
})->with([
    'integer zero' => [0],
    'boolean false' => [false],
    'empty string' => [''],
    'string zero' => ['0'],
    'null value' => [null],
    'empty list' => [[]],
    'empty object' => [new \stdClass()],
]);

it('fails jsonpath criteria when no node matches or root is scalar on both plugin and built-in paths', function (): void {
    $missing = new SuccessCriterion('$response.body', '$.missing', CriterionType::JsonPath);
    $scalar = new SuccessCriterion('$response.body', '$.errorCount', CriterionType::JsonPath);

    $pluginEngine = Expression::create();
    $builtInEngine = new CriteriaEvaluator($pluginEngine);

    $missingPlugin = $pluginEngine->evaluateCriteria([$missing], criteriaStep([$missing]), criteriaContext(['errorCount' => 0]))->results[0];
    $missingBuiltIn = $builtInEngine->evaluateCriteria([$missing], criteriaStep([$missing]), criteriaContext(['errorCount' => 0]))->results[0];
    $scalarPlugin = $pluginEngine->evaluateCriteria([$scalar], criteriaStep([$scalar]), criteriaContext('plain text'))->results[0];
    $scalarBuiltIn = $builtInEngine->evaluateCriteria([$scalar], criteriaStep([$scalar]), criteriaContext('plain text'))->results[0];

    expect($missingPlugin->outcome)->toBe(CriterionOutcome::Failed)
        ->and($missingBuiltIn->outcome)->toBe(CriterionOutcome::Failed)
        ->and($scalarPlugin->outcome)->toBe(CriterionOutcome::Failed)
        ->and($scalarBuiltIn->outcome)->toBe(CriterionOutcome::Failed);
});

it('passes jsonpath and xpath criteria matching falsy values', function (): void {
    $engine = Expression::create();

    $jsonCriterion = new SuccessCriterion('$response.body', '$.errorCount', CriterionType::JsonPath);
    $jsonResult = $engine->evaluateCriteria(
        [$jsonCriterion],
        criteriaStep([$jsonCriterion]),
        criteriaContext(['errorCount' => 0]),
    )->results[0];

    $xpathCriterion = new SuccessCriterion('$response.body', '//errorCount', CriterionType::XPath);
    $xpathResult = $engine->evaluateCriteria(
        [$xpathCriterion],
        criteriaStep([$xpathCriterion]),
        criteriaContext('<root><errorCount>0</errorCount></root>'),
    )->results[0];

    expect($jsonResult->outcome)->toBe(CriterionOutcome::Passed)
        ->and($jsonResult->reason)->toBe(CriterionReason::Evaluated)
        ->and($xpathResult->outcome)->toBe(CriterionOutcome::Passed)
        ->and($xpathResult->reason)->toBe(CriterionReason::Evaluated);
});

it('evaluates xpath criteria with full XPath boolean() semantics across all four result types', function (string $xpath, CriterionOutcome $expected): void {
    $xml = '<root><errorCount>0</errorCount><empty/><flag>false</flag></root>';
    $criterion = new SuccessCriterion('$response.body', $xpath, CriterionType::XPath);

    $result = Expression::create()->evaluateCriteria(
        [$criterion],
        criteriaStep([$criterion]),
        criteriaContext($xml),
    )->results[0];

    expect($result->outcome)->toBe($expected)
        ->and($result->reason)->toBe(CriterionReason::Evaluated);
})->with([
    'node-set matching zero text' => ['//errorCount', CriterionOutcome::Passed],
    'node-set matching empty element' => ['//empty', CriterionOutcome::Passed],
    'node-set matching false text' => ['//flag', CriterionOutcome::Passed],
    'empty node-set' => ['//missing', CriterionOutcome::Failed],
    'boolean true predicate' => ['//errorCount = 0', CriterionOutcome::Passed],
    'boolean false predicate' => ['//errorCount = 1', CriterionOutcome::Failed],
    'number non-zero' => ['count(//errorCount)', CriterionOutcome::Passed],
    'number zero' => ['count(//missing)', CriterionOutcome::Failed],
    'number NaN' => ["number('not-a-number')", CriterionOutcome::Failed],
    'string "0" is truthy in XPath' => ['string(//errorCount)', CriterionOutcome::Passed],
    'string "" is falsy in XPath' => ['string(//empty)', CriterionOutcome::Failed],
]);

it('handles escaped regex delimiters and booleans', function (): void {
    $engine = Expression::create();

    $preEscapedUrl = new SuccessCriterion('$response.body#/url', '^https:\/\/example\.com$', CriterionType::Regex);
    $unescapedUrl = new SuccessCriterion('$response.body#/url', '^https://example\.com$', CriterionType::Regex);
    $backslashThenSlash = new SuccessCriterion('$response.body#/path', '^a\\\\/b$', CriterionType::Regex);
    $boolFalse = new SuccessCriterion('$response.body#/enabled', '^false$', CriterionType::Regex);
    $boolTrue = new SuccessCriterion('$response.body#/active', '^true$', CriterionType::Regex);
    $boolList = new SuccessCriterion('$response.body#/flags', '^true,false$', CriterionType::Regex);

    $context = criteriaContext([
        'url' => 'https://example.com',
        'path' => 'a\\/b',
        'enabled' => false,
        'active' => true,
        'flags' => [true, false],
    ]);

    foreach ([$preEscapedUrl, $unescapedUrl, $backslashThenSlash, $boolFalse, $boolTrue, $boolList] as $criterion) {
        $result = $engine->evaluateCriteria([$criterion], criteriaStep([$criterion]), $context)->results[0];

        expect($result->outcome)->toBe(CriterionOutcome::Passed)
            ->and($result->reason)->toBe(CriterionReason::Evaluated);
    }
});

it('falls back gracefully when a custom selector plugin or custom XpathEvaluator does not implement match semantics', function (mixed $returnValue, CriterionOutcome $expected): void {
    $customJsonPlugin = new class($returnValue) implements SelectorPluginInterface
    {
        public function __construct(private mixed $value) {}

        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::JsonPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return $this->value;
        }

        public function supportedVersions(): array
        {
            return ['rfc9535'];
        }
    };

    $customXpathEvaluator = new class($returnValue) implements XpathEvaluator
    {
        public function __construct(private mixed $value) {}

        public function supportedVersions(): array
        {
            return ['xpath-10'];
        }

        public function query(mixed $rootValue, string $selector, string $version, ?array $namespaces = null): mixed
        {
            return $this->value;
        }
    };

    try {
        SelectorPluginRegistry::reset();
        $registry = SelectorPluginRegistry::create();
        $registry->register(ExpressionType::JsonPath, $customJsonPlugin);
        $registry->register(ExpressionType::XPath, new XpathSelectorPlugin($customXpathEvaluator));

        $engine = Expression::create();
        $jsonCriterion = new SuccessCriterion('$response.body', '$.x', CriterionType::JsonPath);
        $xpathCriterion = new SuccessCriterion('$response.body', '//x', CriterionType::XPath, 'xpath-10');

        $jsonOutcome = $engine->evaluateCriteria([$jsonCriterion], criteriaStep([$jsonCriterion]), criteriaContext(['x' => 1]))->results[0]->outcome;
        $xpathOutcome = $engine->evaluateCriteria([$xpathCriterion], criteriaStep([$xpathCriterion]), criteriaContext('<root/>'))->results[0]->outcome;

        expect($jsonOutcome)->toBe($expected)
            ->and($xpathOutcome)->toBe($expected);
    } finally {
        SelectorPluginRegistry::reset();
    }
})->with([
    'non-empty array' => [['a'], CriterionOutcome::Passed],
    'empty array' => [[], CriterionOutcome::Failed],
    'object' => [new \stdClass(), CriterionOutcome::Passed],
    'boolean true' => [true, CriterionOutcome::Passed],
    'boolean false' => [false, CriterionOutcome::Failed],
    'non-zero number' => [2.5, CriterionOutcome::Passed],
    'zero number' => [0, CriterionOutcome::Failed],
    'NaN' => [NAN, CriterionOutcome::Failed],
    'non-empty string' => ['0', CriterionOutcome::Passed],
    'empty string' => ['', CriterionOutcome::Failed],
    'null' => [null, CriterionOutcome::Failed],
]);
