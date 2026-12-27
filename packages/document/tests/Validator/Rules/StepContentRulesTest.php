<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validation\Rules;

use Alama\Arazzo\Contracts\Spec\Action\FailureEndAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessEndAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Document\Plugins\ValidationRule\StepCriteriaTypeContextRule;
use Alama\Arazzo\Document\Plugins\ValidationRule\StepParametersHaveNameRule;
use Alama\Arazzo\Document\Plugins\ValidationRule\StepRequestBodyReplacementsTargetRule;
use Alama\Arazzo\Document\Plugins\ValidationRule\StepSuccessCriteriaConditionRule;

function stepContentDoc(Step $s): ArazzoDocument
{
    $w = new Workflow('w', null, null, null, [], [$s], [], [], [], []);

    return new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [], [$w], new Components([], [], [], []), []);
}

it('flags empty parameter name', function (): void {
    $step = StepFactory::http(
        'x', null,
        new StepFlow(),
        new StepIo(parameters: [new Parameter('', ParameterIn::Query, 'v')]),
        operationId: 'op',
    );
    $doc = stepContentDoc($step);
    $ec = new ErrorCollector();
    (new StepParametersHaveNameRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(1);
});

it('flags bad replacement target', function (): void {
    $body = new RequestBody(null, [], [new PayloadReplacement('no-slash', 'v')]);
    $step = StepFactory::http(
        'x', null,
        new StepFlow(),
        new StepIo(requestBody: $body),
        operationId: 'op',
    );
    $doc = stepContentDoc($step);
    $ec = new ErrorCollector();
    (new StepRequestBodyReplacementsTargetRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(1);
});

it('flags whitespace-only condition', function (): void {
    $crit = new SuccessCriterion(null, '   ', null);
    $step = StepFactory::http(
        'x', null,
        new StepFlow(),
        new StepIo(successCriteria: [$crit]),
        operationId: 'op',
    );
    $doc = stepContentDoc($step);
    $ec = new ErrorCollector();
    (new StepSuccessCriteriaConditionRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(1);
});

it('flags jsonpath criterion missing context', function (): void {
    $crit = new SuccessCriterion(null, '$.id != null', CriterionType::JsonPath);
    $step = StepFactory::http(
        'x', null,
        new StepFlow(),
        new StepIo(successCriteria: [$crit]),
        operationId: 'op',
    );
    $doc = stepContentDoc($step);
    $ec = new ErrorCollector();
    (new StepCriteriaTypeContextRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(1);
});

it('skips reusable parameters in StepParametersHaveNameRule', function (): void {
    $step = StepFactory::http(
        'x', null,
        new StepFlow(),
        new StepIo(parameters: [new Reusable('$components.parameters.p')]),
        operationId: 'op',
    );
    $doc = stepContentDoc($step);
    $ec = new ErrorCollector();
    (new StepParametersHaveNameRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toBe([]);
});

it('validates action and component criteria in StepCriteriaTypeContextRule', function (): void {
    $badJsonPath = new SuccessCriterion(null, '$.id', CriterionType::JsonPath);
    $badXPath = new SuccessCriterion('   ', '//id', CriterionType::XPath);
    $badRegex = new SuccessCriterion(null, '^ok$', CriterionType::Regex);
    $goodJsonPath = new SuccessCriterion('$response.body', '$.id', CriterionType::JsonPath);

    $step = StepFactory::http(
        'x', null,
        new StepFlow(
            onSuccess: [
                new Reusable('$components.successActions.done'),
                new SuccessEndAction('stepOk', [$badJsonPath, $goodJsonPath]),
            ],
            onFailure: [
                new FailureEndAction('stepFail', [$badXPath]),
            ],
        ),
        new StepIo(),
        operationId: 'op',
    );

    $workflow = new Workflow(
        'w',
        null,
        null,
        null,
        [],
        [$step],
        [new SuccessEndAction('wfOk', [$badRegex])],
        [new FailureEndAction('wfFail', [$badJsonPath]), new Reusable('$components.failureActions.abort')],
        [],
        [],
    );

    $doc = new ArazzoDocument(
        '1.0.1',
        new Info('T', null, null, '1'),
        [],
        [$workflow],
        new Components(
            [],
            [],
            ['done' => new SuccessEndAction('done', [$badXPath])],
            ['abort' => new FailureEndAction('abort', [$badRegex])],
        ),
        [],
    );

    $ec = new ErrorCollector();
    (new StepCriteriaTypeContextRule())->check($doc, SymbolTable::build($doc), $ec);

    $paths = array_map(static fn ($e): string => $e->path, $ec->errors());
    $codes = array_unique(array_map(static fn ($e): string => $e->code, $ec->errors()));

    expect($codes)->toBe(['step.criteria_type_context'])
        ->and($paths)->toBe([
            '/workflows/0/steps/0/onSuccess/1/criteria/0/context',
            '/workflows/0/steps/0/onFailure/0/criteria/0/context',
            '/workflows/0/successActions/0/criteria/0/context',
            '/workflows/0/failureActions/0/criteria/0/context',
            '/components/successActions/done/criteria/0/context',
            '/components/failureActions/abort/criteria/0/context',
        ]);
});
