<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Support;

use Alama\Arazzo\Contracts\Spec\Action\FailureEndAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessEndAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Expression\Plugins\ValidationRule\ExpressionJsonPointerSyntaxRule;
use Alama\Arazzo\Expression\Plugins\ValidationRule\ExpressionSyntaxRule;
use Alama\Arazzo\Expression\Plugins\ValidationRule\ExpressionUnresolvedInputRefRule;
use Alama\Arazzo\Expression\Support\ExpressionWalker;

it('walks bare expressions and nested payloads', function (): void {
    $step = StepFactory::http(
        stepId: 'createOrder',
        description: null,
        flow: new StepFlow(),
        io: new StepIo(
            parameters: [
                new Parameter('user', ParameterIn::Query, '$inputs.nonexistent'),
                new Reusable('$components.parameters.shared', '$inputs.reusableMissing'),
            ],
            requestBody: new RequestBody(
                contentType: 'application/json',
                payload: [
                    '$ref' => '$response.body#/a~2b',
                    'nested' => [
                        'braced' => '{$inputs.nestedMissing}',
                        'plain' => 'literal-text',
                    ],
                ],
            ),
        ),
        operationId: 'createOrder',
    );

    $components = new Components(
        inputs: [
            'order_input' => [
                'type' => 'object',
                'properties' => [
                    'declaredInput' => ['type' => 'string'],
                ],
            ],
        ],
        parameters: [
            'shared' => new Parameter('shared', ParameterIn::Header, '$inputs.declaredInput'),
            'badComponentParam' => new Parameter('bad', ParameterIn::Header, '$workflows/wf1/inputs/foo'),
        ],
        successActions: [
            'ok' => new SuccessEndAction(
                name: 'ok',
                criteria: [new SuccessCriterion(context: null, condition: '$statusCode == 200', type: null)],
            ),
        ],
        failureActions: [
            'fail' => new FailureEndAction(
                name: 'fail',
                criteria: [new SuccessCriterion(context: null, condition: '$statusCode == 500', type: null)],
            ),
        ],
    );

    $wf = new Workflow(
        workflowId: 'main',
        summary: null,
        description: null,
        inputs: ['$ref' => '#/components/inputs/order_input'],
        dependsOn: [],
        steps: [$step],
        successActions: [],
        failureActions: [],
        outputs: [],
        parameters: [
            new Parameter('okParam', ParameterIn::Query, '$inputs.declaredInput'),
        ],
    );

    $doc = new ArazzoDocument('1.0.0', new Info('Walker Test', null, null, '1.0'), [], [$wf], $components, []);
    $symbols = SymbolTable::build($doc);

    $sites = iterator_to_array((new ExpressionWalker())->walk($doc, $symbols), false);
    $raws = array_map(static fn ($site): string => $site->expression->raw, $sites);

    expect($raws)
        ->toContain('$inputs.nonexistent')
        ->toContain('$inputs.reusableMissing')
        ->toContain('$response.body#/a~2b')
        ->toContain('{$inputs.nestedMissing}')
        ->toContain('$workflows/wf1/inputs/foo')
        ->toContain('$inputs.declaredInput')
        ->not->toContain('literal-text');

    $errors = new ErrorCollector();
    (new ExpressionUnresolvedInputRefRule())->check($doc, $symbols, $errors);
    (new ExpressionJsonPointerSyntaxRule())->check($doc, $symbols, $errors);
    (new ExpressionSyntaxRule())->check($doc, $symbols, $errors);

    $codes = array_map(static fn ($e): string => $e->code, $errors->errors());
    $messages = array_map(static fn ($e): string => $e->message, $errors->errors());

    expect($codes)
        ->toContain('expr.unresolved_input_ref')
        ->toContain('expr.jsonpointer_syntax')
        ->toContain('expr.syntax');

    // `$ref: "#/components/inputs/order_input"` resolves `declaredInput`, so it must NOT fail.
    expect(implode("\n", $messages))
        ->toContain('nonexistent')
        ->toContain('reusableMissing')
        ->toContain('nestedMissing')
        ->not->toContain('declaredInput');
});
