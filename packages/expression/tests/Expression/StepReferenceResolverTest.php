<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Spec\ResponseTransfer;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Internal\StepReferenceResolver;
use Alama\Arazzo\Expression\Internal\ValueReader;
use Alama\Arazzo\Expression\JsonPointer;
use Alama\Arazzo\Expression\Parser;

it('resolves array index', function (): void {
    $parser = new Parser();
    $ast = $parser->parse('{$steps.getPetsByStatus.outputs.availablePets[0].id}');

    $context = new WorkflowContext(
        definitionId: 'test',
        steps: [
            'getPetsByStatus' => [
                'outputs' => [
                    'availablePets' => [
                        ['id' => 1, 'name' => 'Buddy'],
                        ['id' => 2, 'name' => 'Max'],
                    ],
                ],
            ],
        ],
    );

    $resolver = new StepReferenceResolver(new ValueReader(new JsonPointer()));
    $evaluation = new EvaluationContext($context, step: 'getPetsByStatus');

    expect($resolver->resolve($ast, $evaluation))->toBe(1);
});

it('unwraps ResponseTransferInterface views and rawBody through ValueReader::body()', function (): void {
    $reader = new ValueReader(new JsonPointer());

    $jsonTransfer = new ResponseTransfer(status: 200, headers: [], rawBody: '{"id":7}', views: ['json' => ['id' => 7]]);
    $protoTransfer = new ResponseTransfer(status: 200, headers: [], rawBody: "\x08\x0f", views: ['proto' => ['result' => 15]]);
    $xmlTransfer = new ResponseTransfer(status: 200, headers: [], rawBody: '<ok/>', views: ['xml' => '<result>10</result>']);
    $rawTransfer = new ResponseTransfer(status: 200, headers: [], rawBody: 'plain-body');

    expect($reader->body(['transfer' => $jsonTransfer], '/id'))->toBe(7)
        ->and($reader->body(['transfer' => $protoTransfer], '/result'))->toBe(15)
        ->and($reader->body(['transfer' => $xmlTransfer], null))->toBe('<result>10</result>')
        ->and($reader->body($rawTransfer, null))->toBe('plain-body');
});
