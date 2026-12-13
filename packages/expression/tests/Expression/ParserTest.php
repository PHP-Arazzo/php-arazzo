<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Contracts\Data\ExpressionReference;
use Alama\Arazzo\Contracts\Data\ReferenceKind;
use Alama\Arazzo\Contracts\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Expression\Ast\ComponentRef;
use Alama\Arazzo\Expression\Ast\HttpMetaRef;
use Alama\Arazzo\Expression\Ast\InputRef;
use Alama\Arazzo\Expression\Ast\MessageRef;
use Alama\Arazzo\Expression\Ast\OutputPart;
use Alama\Arazzo\Expression\Ast\OutputRef;
use Alama\Arazzo\Expression\Ast\RequestPart;
use Alama\Arazzo\Expression\Ast\ResponsePart;
use Alama\Arazzo\Expression\Ast\SelfRef;
use Alama\Arazzo\Expression\Ast\SourceRef;
use Alama\Arazzo\Expression\Ast\StepRef;
use Alama\Arazzo\Expression\Ast\WorkflowRef;
use Alama\Arazzo\Expression\Parser;
use Alama\Arazzo\Expression\Parser as ExprParser;

it('parses $inputs.name', function (): void {
    $ast = (new ExprParser())->parse('{$inputs.userId}');
    expect($ast)->toBeInstanceOf(InputRef::class)
        ->and($ast->name)->toBe('userId');
});

it('parses $steps.s.outputs.o', function (): void {
    $ast = (new ExprParser())->parse('{$steps.fetch.outputs.user}');
    expect($ast)->toBeInstanceOf(StepRef::class)
        ->and($ast->stepId)->toBe('fetch')
        ->and($ast->part)->toBeInstanceOf(OutputPart::class)
        ->and($ast->part->name)->toBe('user');
});

it('parses $steps.s.response.body#/x/0', function (): void {
    $ast = (new ExprParser())->parse('{$steps.s.response.body#/x/0}');
    expect($ast->part)->toBeInstanceOf(ResponsePart::class)
        ->and($ast->part->httpPart)->toBe('body')
        ->and($ast->part->jsonPointer)->toBe('/x/0');
});

it('parses $workflows.w.outputs.o', function (): void {
    $ast = (new ExprParser())->parse('{$workflows.main.outputs.token}');
    expect($ast)->toBeInstanceOf(WorkflowRef::class)
        ->and($ast->workflowId)->toBe('main')
        ->and($ast->partKind)->toBe('outputs')
        ->and($ast->name)->toBe('token');
});

it('parses $sourceDescriptions.api with subpath', function (): void {
    $ast = (new ExprParser())->parse('{$sourceDescriptions.api.workflows.x}');
    expect($ast)->toBeInstanceOf(SourceRef::class)
        ->and($ast->name)->toBe('api')
        ->and($ast->subPath)->toBe('workflows.x');
});

it('parses $components.parameters.name', function (): void {
    $ast = (new ExprParser())->parse('{$components.parameters.Trace}');
    expect($ast)->toBeInstanceOf(ComponentRef::class)
        ->and($ast->type)->toBe('parameters')
        ->and($ast->name)->toBe('Trace');
});

it('parses $statusCode', function (): void {
    $ast = (new ExprParser())->parse('{$statusCode}');
    expect($ast)->toBeInstanceOf(HttpMetaRef::class)
        ->and($ast->field)->toBe('statusCode');
});

it('rejects unknown root token', function (): void {
    (new ExprParser())->parse('{$foobar}');
})->throws(ExpressionSyntaxException::class);

it('parses $request.query.name', function () {
    $ast = (new Parser())->parse('$request.query.page');
    expect($ast)->toBeInstanceOf(StepRef::class)
        ->and($ast->stepId)->toBeNull()
        ->and($ast->part)->toBeInstanceOf(RequestPart::class)
        ->and($ast->part->httpPart)->toBe('query')
        ->and($ast->part->headerName)->toBe('page');
});

it('parses $request.path.id', function () {
    $ast = (new Parser())->parse('$request.path.id');
    expect($ast)->toBeInstanceOf(StepRef::class)
        ->and($ast->part)->toBeInstanceOf(RequestPart::class)
        ->and($ast->part->httpPart)->toBe('path')
        ->and($ast->part->headerName)->toBe('id');
});

it('parses $steps.s.request.query.name and $steps.s.request.path.id', function () {
    $parser = new Parser();

    $query = $parser->parse('$steps.s.request.query.page');
    expect($query)->toBeInstanceOf(StepRef::class)
        ->and($query->part)->toBeInstanceOf(RequestPart::class)
        ->and($query->part->httpPart)->toBe('query')
        ->and($query->part->headerName)->toBe('page');

    $path = $parser->parse('$steps.s.request.path.id');
    expect($path->part->httpPart)->toBe('path')
        ->and($path->part->headerName)->toBe('id');
});

it('parses $inputs.name#/pointer (1.1)', function () {
    $ast = (new Parser())->parse('$inputs.user#/address/city');
    expect($ast)->toBeInstanceOf(InputRef::class)
        ->and($ast->name)->toBe('user')
        ->and($ast->jsonPointer)->toBe('/address/city');
});

it('parses $outputs.name#/pointer (1.1)', function () {
    $ast = (new Parser())->parse('$outputs.token');
    expect($ast)->toBeInstanceOf(OutputRef::class)
        ->and($ast->jsonPointer)->toBeNull();

    $withPtr = (new Parser())->parse('$outputs.token#/claims/sub');
    expect($withPtr->jsonPointer)->toBe('/claims/sub');
});

it('parses $steps.s.outputs.o#/pointer (1.1)', function () {
    $ast = (new Parser())->parse('$steps.fetch.outputs.user#/profile/email');
    expect($ast)->toBeInstanceOf(StepRef::class)
        ->and($ast->part)->toBeInstanceOf(OutputPart::class)
        ->and($ast->part->jsonPointer)->toBe('/profile/email');
});

it('parses array index on output', function (): void {
    $ast = (new Parser())->parse('{$steps.getPetsByStatus.outputs.availablePets[0].id}');
    expect($ast)->toBeInstanceOf(StepRef::class)
        ->and($ast->stepId)->toBe('getPetsByStatus')
        ->and($ast->part)->toBeInstanceOf(OutputPart::class)
        ->and($ast->part->name)->toBe('availablePets')
        ->and($ast->part->jsonPointer)->toBe('/0/id');
});

it('parses $message.header.Name and $message.payload#/ptr (1.1)', function () {
    $parser = new Parser();

    $header = $parser->parse('$message.header.X-Trace');
    expect($header)->toBeInstanceOf(MessageRef::class)
        ->and($header->part)->toBe('header')
        ->and($header->name)->toBe('X-Trace');

    $payload = $parser->parse('$message.payload#/order/id');
    expect($payload)->toBeInstanceOf(MessageRef::class)
        ->and($payload->part)->toBe('payload')
        ->and($payload->jsonPointer)->toBe('/order/id');
});

it('parses bare $self (1.1)', function () {
    expect((new Parser())->parse('$self'))->toBeInstanceOf(SelfRef::class);
});

it('rejects malformed message and self forms', function (string $raw): void {
    (new Parser())->parse($raw);
})->throws(ExpressionSyntaxException::class)->with([
    '$message',
    '$message.payload.extra',
    '$self.url',
]);

it('projects every reference form to the expected ExpressionReference', function (string $raw, ExpressionReference $expected): void {
    $ref = (new Parser())->projectReferences($raw);

    expect($ref)->toBeInstanceOf(ExpressionReference::class);
    foreach (['kind', 'target', 'part', 'name', 'httpPart', 'jsonPointer'] as $field) {
        expect($ref->{$field})->toBe($expected->{$field});
    }
})->with([
    '$inputs.userId' => ['$inputs.userId', new ExpressionReference(ReferenceKind::Input, 'userId')],
    '$inputs.userId#/ptr' => ['$inputs.userId#/address/city', new ExpressionReference(ReferenceKind::Input, 'userId', jsonPointer: '/address/city')],
    '$outputs.token' => ['$outputs.token', new ExpressionReference(ReferenceKind::Output, 'token')],
    '$steps.s.outputs.o' => ['$steps.fetch.outputs.user', new ExpressionReference(ReferenceKind::Step, 'fetch', 'outputs', 'user')],
    '$steps.s.outputs.o#/ptr' => ['$steps.fetch.outputs.user#/profile/email', new ExpressionReference(ReferenceKind::Step, 'fetch', 'outputs', 'user', jsonPointer: '/profile/email')],
    '$steps.s.inputs.i' => ['$steps.fetch.inputs.query', new ExpressionReference(ReferenceKind::Step, 'fetch', 'inputs', 'query')],
    '$steps.s.request.query.n' => ['$steps.fetch.request.query.page', new ExpressionReference(ReferenceKind::Step, 'fetch', 'request', 'page', 'query')],
    '$steps.s.response.body#/ptr' => ['$steps.s.response.body#/x/0', new ExpressionReference(ReferenceKind::Step, 's', 'response', httpPart: 'body', jsonPointer: '/x/0')],
    '$request.query.n (current step)' => ['$request.query.page', new ExpressionReference(ReferenceKind::Step, null, 'request', 'page', 'query')],
    '$response.url (current step)' => ['$response.url', new ExpressionReference(ReferenceKind::Step, null, 'response', httpPart: 'url')],
    '$workflows.w.outputs.o' => ['$workflows.main.outputs.token', new ExpressionReference(ReferenceKind::Workflow, 'main', 'outputs', 'token')],
    '$sourceDescriptions.api.sub' => ['$sourceDescriptions.api.workflows.x', new ExpressionReference(ReferenceKind::Source, 'api', name: 'workflows.x')],
    '$sourceDescriptions.api (no sub)' => ['$sourceDescriptions.api', new ExpressionReference(ReferenceKind::Source, 'api')],
    '$components.type.name' => ['$components.parameters.Trace', new ExpressionReference(ReferenceKind::Component, 'parameters', name: 'Trace')],
    '$message.header.name' => ['$message.header.X-Trace', new ExpressionReference(ReferenceKind::Message, part: 'header', name: 'X-Trace')],
    '$message.payload#/ptr' => ['$message.payload#/order/id', new ExpressionReference(ReferenceKind::Message, part: 'payload', jsonPointer: '/order/id')],
    '$statusCode' => ['$statusCode', new ExpressionReference(ReferenceKind::HttpMeta, httpPart: 'statusCode')],
    '$self' => ['$self', new ExpressionReference(ReferenceKind::Self)],
]);

it('accepts $steps.<id>.outputs as an all-outputs selector payload (R4)', function (): void {
    $ast = (new ExprParser())->parse('$steps.previous.outputs');
    expect($ast)->toBeInstanceOf(StepRef::class)
        ->and($ast->stepId)->toBe('previous')
        ->and($ast->part)->toBeInstanceOf(OutputPart::class)
        ->and($ast->part->name)->toBeNull();

    // The wrapped `{$...}` spelling must resolve to the same all-outputs form.
    $wrapped = (new ExprParser())->parse('{$steps.previous.outputs}');
    expect($wrapped)->toBeInstanceOf(StepRef::class)
        ->and($wrapped->stepId)->toBe('previous')
        ->and($wrapped->part)->toBeInstanceOf(OutputPart::class)
        ->and($wrapped->part->name)->toBeNull();
});

it('rejects $response.body.<name> per ABNF body-reference (R1/S1)', function (): void {
    (new ExprParser())->parse('$response.body.token');
})->throws(ExpressionSyntaxException::class);

it('rejects $response.headers.<x> per ABNF header-reference (R2/S2)', function (): void {
    (new ExprParser())->parse('$response.headers.X-Request-Id');
})->throws(ExpressionSyntaxException::class);

it('handles rfc6901 pointer chars chained accessors and strict workflows', function (): void {
    $parser = new Parser();

    $dotted = $parser->projectReferences('$response.body#/user.name');
    expect($dotted)->not->toBeNull()
        ->and($dotted->jsonPointer)->toBe('/user.name');

    $spacedUtf8 = $parser->projectReferences('$response.body#/first name/café');
    expect($spacedUtf8)->not->toBeNull()
        ->and($spacedUtf8->jsonPointer)->toBe('/first name/café');

    $chainedStep = $parser->projectReferences('$steps.s1.outputs.items[0].user.name');
    expect($chainedStep)->not->toBeNull()
        ->and($chainedStep->target)->toBe('s1')
        ->and($chainedStep->name)->toBe('items')
        ->and($chainedStep->jsonPointer)->toBe('/0/user/name');

    $chainedInput = $parser->projectReferences('$inputs.items[0].user.name');
    expect($chainedInput)->not->toBeNull()
        ->and($chainedInput->target)->toBe('items')
        ->and($chainedInput->jsonPointer)->toBe('/0/user/name');

    $workflowWithPtr = $parser->projectReferences('$workflows.wf1.outputs.user#/id');
    expect($workflowWithPtr)->not->toBeNull()
        ->and($workflowWithPtr->target)->toBe('wf1')
        ->and($workflowWithPtr->part)->toBe('outputs')
        ->and($workflowWithPtr->name)->toBe('user')
        ->and($workflowWithPtr->jsonPointer)->toBe('/id');

    expect(fn () => $parser->parse('$workflows/wf1/inputs/foo'))
        ->toThrow(ExpressionSyntaxException::class);
});
