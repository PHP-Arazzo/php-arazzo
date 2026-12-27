<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validation\Rules;

use Alama\Arazzo\Contracts\Spec\Action\FailureEndAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessEndAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Document\Plugins\ValidationRule\StepSuccessCriteriaConditionRule;

function critDoc(SuccessCriterion $crit): ArazzoDocument
{
    $step = StepFactory::http(
        'x', null,
        new StepFlow(),
        new StepIo(successCriteria: [$crit]),
        operationId: 'op',
    );
    $w = new Workflow('w', null, null, null, [], [$step], [], [], [], []);

    return new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [], [$w], new Components([], [], [], []), []);
}

it('flags empty condition', function (): void {
    $doc = critDoc(new SuccessCriterion(null, '   ', null));
    $ec = new ErrorCollector();
    (new StepSuccessCriteriaConditionRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(1);
});

it('flags simple condition missing a valid operator', function (): void {
    $doc = critDoc(new SuccessCriterion(null, 'status', CriterionType::Simple));
    $ec = new ErrorCollector();
    (new StepSuccessCriteriaConditionRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.success_criteria_condition')
        ->and($ec->errors()[0]->message)->toContain('missing a valid operator');
});

it('flags simple condition using invalid assignment operator', function (): void {
    $doc = critDoc(new SuccessCriterion(null, 'status = 200', CriterionType::Simple));
    $ec = new ErrorCollector();
    (new StepSuccessCriteriaConditionRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.success_criteria_condition')
        ->and($ec->errors()[0]->message)->toContain('invalid assignment operator');
});

it('accepts simple condition with a valid operator', function (): void {
    $doc = critDoc(new SuccessCriterion(null, 'status == 200', CriterionType::Simple));
    $ec = new ErrorCollector();
    (new StepSuccessCriteriaConditionRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toBe([]);
});

it('skips operator check for non-simple criterion type', function (): void {
    $doc = critDoc(new SuccessCriterion(null, 'status', CriterionType::JsonPath));
    $ec = new ErrorCollector();
    (new StepSuccessCriteriaConditionRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toBe([]);
});

it('validates action and component criteria with exact JSON pointers', function (): void {
    $empty = new SuccessCriterion(null, '   ', null);
    $badAssign = new SuccessCriterion('$statusCode', '$statusCode = 200', CriterionType::Simple);
    $missingOp = new SuccessCriterion(null, '$statusCode', null);
    $valid = new SuccessCriterion(null, '$statusCode == 200', null);

    $step = StepFactory::http(
        'x', null,
        new StepFlow(
            onSuccess: [
                new Reusable('$components.successActions.done'),
                new SuccessEndAction('stepOk', [$empty, $valid]),
            ],
            onFailure: [
                new FailureEndAction('stepFail', [$badAssign]),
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
        [new SuccessEndAction('wfOk', [$missingOp])],
        [new FailureEndAction('wfFail', [$empty]), new Reusable('$components.failureActions.abort')],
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
            ['done' => new SuccessEndAction('done', [$badAssign])],
            ['abort' => new FailureEndAction('abort', [$missingOp])],
        ),
        [],
    );

    $ec = new ErrorCollector();
    (new StepSuccessCriteriaConditionRule())->check($doc, SymbolTable::build($doc), $ec);

    $paths = array_map(static fn ($e): string => $e->path, $ec->errors());
    $codes = array_unique(array_map(static fn ($e): string => $e->code, $ec->errors()));

    expect($codes)->toBe(['step.success_criteria_condition'])
        ->and($paths)->toBe([
            '/workflows/0/steps/0/onSuccess/1/criteria/0/condition',
            '/workflows/0/steps/0/onFailure/0/criteria/0/condition',
            '/workflows/0/successActions/0/criteria/0/condition',
            '/workflows/0/failureActions/0/criteria/0/condition',
            '/components/successActions/done/criteria/0/condition',
            '/components/failureActions/abort/criteria/0/condition',
        ]);
});
