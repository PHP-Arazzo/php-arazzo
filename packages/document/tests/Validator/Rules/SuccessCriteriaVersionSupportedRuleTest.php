<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validation\Rules;

use Alama\Arazzo\Contracts\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\FailureEndAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessEndAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Expression\Plugins\ValidationRule\SuccessCriteriaVersionSupportedRule;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;

function versionRuleDoc(SuccessCriterion $c, SpecVersion $specVersion = SpecVersion::V1_0): ArazzoDocument
{
    $step = StepFactory::http('x', null, new StepFlow(), new StepIo(successCriteria: [$c]), operationId: 'op');
    $w = new Workflow('w', null, null, null, [], [$step], [], [], [], []);

    return new ArazzoDocument(
        arazzo: $specVersion->value,
        info: new Info('T', null, null, '1'),
        sourceDescriptions: [],
        workflows: [$w],
        components: new Components([], [], [], []),
        specificationExtensions: [],
        specVersion: $specVersion,
    );
}

/**
 * @param  list<string>  $versions
 */
function stubJsonPathRegistry(array $versions): SelectorPluginRegistry
{
    $plugin = new class($versions) implements SelectorPluginInterface
    {
        /** @param list<string> $versions */
        public function __construct(private readonly array $versions) {}

        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::JsonPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return $rootValue;
        }

        public function matches(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): bool
        {
            return true;
        }

        public function supportedVersions(): array
        {
            return $this->versions;
        }
    };

    return SelectorPluginRegistry::make()->withPlugin(ExpressionType::JsonPath, $plugin);
}

it('accepts the xpath versions the evaluator implements', function (string $version): void {
    $c = new SuccessCriterion(null, '/users/id', CriterionType::XPath, $version);
    $doc = versionRuleDoc($c);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule(['xpath-10', 'xpath-31']))->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(0);
})->with(['xpath-10', 'xpath-31']);

it('rejects a spec-recognised xpath version the evaluator cannot implement', function (string $version): void {
    $c = new SuccessCriterion(null, '/users/id', CriterionType::XPath, $version);
    $doc = versionRuleDoc($c);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule(['xpath-10', 'xpath-31']))->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.success_criteria_version_supported')
        ->and($ec->errors()[0]->message)->toContain($version)
        ->and($ec->errors()[0]->message)->toContain('xpath-10')
        ->and($ec->errors()[0]->message)->toContain('xpath-31');
})->with(['xpath-20', 'xpath-30']);

it('rejects a version outside the specification vocabulary', function (): void {
    $c = new SuccessCriterion(null, '/users/id', CriterionType::XPath, 'xpath-99');
    $doc = versionRuleDoc($c);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->message)->toContain('xpath-99')
        ->and($ec->errors()[0]->message)->toContain('xpath-10')
        ->and($ec->errors()[0]->message)->toContain('xpath-31');
});

it('takes the supported set from the evaluator it is constructed with', function (): void {
    $c = new SuccessCriterion(null, '/users/id', CriterionType::XPath, 'xpath-31');
    $doc = versionRuleDoc($c);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule(['xpath-10', 'xpath-31']))->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(0);
});

it('accepts xpath with no version pinned', function (): void {
    $c = new SuccessCriterion(null, '/users/id', CriterionType::XPath, null);
    $doc = versionRuleDoc($c);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(0);
});

it('ignores version on simple and regex criterion types', function (CriterionType $type): void {
    $c = new SuccessCriterion(null, 'true', $type, 'not-a-version');
    $doc = versionRuleDoc($c);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(0);
})->with([
    'simple' => [CriterionType::Simple],
    'regex' => [CriterionType::Regex],
]);

it('accepts jsonpath with no version pinned across spec versions', function (SpecVersion $specVersion): void {
    $c = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath, null);
    $doc = versionRuleDoc($c, $specVersion);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(0);
})->with([
    '1.0' => [SpecVersion::V1_0],
    '1.1' => [SpecVersion::V1_1],
    '1.2' => [SpecVersion::V1_2],
]);

it('accepts rfc9535 jsonpath version on 1.1 and 1.2 with the default registry', function (SpecVersion $specVersion): void {
    $c = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath, 'rfc9535');
    $doc = versionRuleDoc($c, $specVersion);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(0);
})->with([
    '1.1' => [SpecVersion::V1_1],
    '1.2' => [SpecVersion::V1_2],
]);

it('rejects rfc9535 jsonpath version on Arazzo 1.0 documents', function (): void {
    $c = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath, 'rfc9535');
    $doc = versionRuleDoc($c, SpecVersion::V1_0);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.success_criteria_version_supported')
        ->and($ec->errors()[0]->path)->toBe('/workflows/0/steps/0/successCriteria/0/type/version')
        ->and($ec->errors()[0]->message)->toContain('rfc9535')
        ->and($ec->errors()[0]->message)->toContain('draft-goessner-dispatch-jsonpath-00');
});

it('rejects unrecognised jsonpath versions across spec versions', function (SpecVersion $specVersion, string $version): void {
    $c = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath, $version);
    $doc = versionRuleDoc($c, $specVersion);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.success_criteria_version_supported')
        ->and($ec->errors()[0]->path)->toBe('/workflows/0/steps/0/successCriteria/0/type/version')
        ->and($ec->errors()[0]->message)->toContain($version);
})->with([
    '1.0 bogus' => [SpecVersion::V1_0, 'not-a-version'],
    '1.0 xpath spelling' => [SpecVersion::V1_0, 'xpath-10'],
    '1.1 bogus' => [SpecVersion::V1_1, 'not-a-version'],
    '1.1 xpath spelling' => [SpecVersion::V1_1, 'xpath-10'],
    '1.2 xpath spelling' => [SpecVersion::V1_2, 'xpath-99'],
]);

it('rejects draft-goessner-dispatch-jsonpath-00 when the default registry only supports rfc9535', function (SpecVersion $specVersion): void {
    $c = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath, 'draft-goessner-dispatch-jsonpath-00');
    $doc = versionRuleDoc($c, $specVersion);
    $ec = new ErrorCollector();

    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.success_criteria_version_supported')
        ->and($ec->errors()[0]->path)->toBe('/workflows/0/steps/0/successCriteria/0/type/version')
        ->and($ec->errors()[0]->message)->toContain('draft-goessner-dispatch-jsonpath-00')
        ->and($ec->errors()[0]->message)->toContain('rfc9535');
})->with([
    '1.0' => [SpecVersion::V1_0],
    '1.1' => [SpecVersion::V1_1],
    '1.2' => [SpecVersion::V1_2],
]);

it('accepts draft-goessner-dispatch-jsonpath-00 when a custom selector plugin declares support', function (SpecVersion $specVersion): void {
    $c = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath, 'draft-goessner-dispatch-jsonpath-00');
    $doc = versionRuleDoc($c, $specVersion);
    $ec = new ErrorCollector();
    $registry = stubJsonPathRegistry(['rfc9535', 'draft-goessner-dispatch-jsonpath-00']);

    (new SuccessCriteriaVersionSupportedRule(selectorRegistry: $registry))->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(0);
})->with([
    '1.0' => [SpecVersion::V1_0],
    '1.1' => [SpecVersion::V1_1],
    '1.2' => [SpecVersion::V1_2],
]);

it('rejects rfc9535 when the bound jsonpath selector plugin declares no supported versions', function (): void {
    $c = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath, 'rfc9535');
    $doc = versionRuleDoc($c, SpecVersion::V1_1);
    $ec = new ErrorCollector();
    $registry = stubJsonPathRegistry([]);

    (new SuccessCriteriaVersionSupportedRule(selectorRegistry: $registry))->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.success_criteria_version_supported')
        ->and($ec->errors()[0]->message)->toContain('rfc9535')
        ->and($ec->errors()[0]->message)->toContain('none');
});

it('validates xpath and jsonpath criterion versions across steps, actions, and components with exact pointers', function (CriterionType $type, string $badVersion): void {
    $criterion = new SuccessCriterion('$response.body', $type === CriterionType::JsonPath ? '$.id' : '/root/id', $type, $badVersion);

    $step = StepFactory::http(
        's1',
        null,
        new StepFlow(
            onSuccess: [
                new Reusable('$components.successActions.done'),
                new SuccessEndAction('stepOk', [$criterion]),
            ],
            onFailure: [
                new Reusable('$components.failureActions.fail'),
                new FailureEndAction('stepFail', [$criterion]),
            ],
            onTimeout: [
                new FailureEndAction('stepTimeout', [$criterion]),
            ],
            onCancel: [
                new FailureEndAction('stepCancel', [$criterion]),
            ],
        ),
        new StepIo(successCriteria: [$criterion]),
        operationId: 'op',
    );

    $workflow = new Workflow(
        'w',
        null,
        null,
        null,
        [],
        [$step],
        [
            new Reusable('$components.successActions.done'),
            new SuccessEndAction('wfOk', [$criterion]),
        ],
        [
            new Reusable('$components.failureActions.fail'),
            new FailureEndAction('wfFail', [$criterion]),
        ],
        [],
        [],
    );

    $doc = new ArazzoDocument(
        arazzo: SpecVersion::V1_1->value,
        info: new Info('T', null, null, '1'),
        sourceDescriptions: [],
        workflows: [$workflow],
        components: new Components(
            successActions: [
                'done' => new SuccessEndAction('done', [$criterion]),
                'a/b~c' => new SuccessEndAction('a/b~c', [$criterion]),
            ],
            failureActions: [
                'fail' => new FailureEndAction('fail', [$criterion]),
            ],
        ),
        specificationExtensions: [],
        specVersion: SpecVersion::V1_1,
    );

    $ec = new ErrorCollector();
    (new SuccessCriteriaVersionSupportedRule())->check($doc, SymbolTable::build($doc), $ec);

    $paths = array_map(static fn ($e): string => $e->path, $ec->errors());
    $codes = array_unique(array_map(static fn ($e): string => $e->code, $ec->errors()));

    expect($codes)->toBe(['step.success_criteria_version_supported'])
        ->and($paths)->toBe([
            '/workflows/0/steps/0/successCriteria/0/type/version',
            '/workflows/0/steps/0/onSuccess/1/criteria/0/type/version',
            '/workflows/0/steps/0/onFailure/1/criteria/0/type/version',
            '/workflows/0/steps/0/onTimeout/0/criteria/0/type/version',
            '/workflows/0/steps/0/onCancel/0/criteria/0/type/version',
            '/workflows/0/successActions/1/criteria/0/type/version',
            '/workflows/0/failureActions/1/criteria/0/type/version',
            '/components/successActions/done/criteria/0/type/version',
            '/components/successActions/a~1b~0c/criteria/0/type/version',
            '/components/failureActions/fail/criteria/0/type/version',
        ]);
})->with([
    'xpath unrecognised' => [CriterionType::XPath, 'xpath-99'],
    'xpath unsupported' => [CriterionType::XPath, 'xpath-20'],
    'jsonpath unrecognised' => [CriterionType::JsonPath, 'not-a-version'],
    'jsonpath unsupported' => [CriterionType::JsonPath, 'draft-goessner-dispatch-jsonpath-00'],
]);
