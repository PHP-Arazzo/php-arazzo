<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Dto;

use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;

it('maps enum spec strings', function (): void {
    expect(SourceType::from('openapi'))->toBe(SourceType::Openapi)
        ->and(ParameterIn::from('query'))->toBe(ParameterIn::Query)
        ->and(CriterionType::from('jsonpath'))->toBe(CriterionType::JsonPath);
});

it('distinguishes spec and extension cases on ParameterIn and normalizes raw tokens', function (): void {
    expect(ParameterIn::Path->isSpec())->toBeTrue()
        ->and(ParameterIn::Query->isSpec())->toBeTrue()
        ->and(ParameterIn::Header->isSpec())->toBeTrue()
        ->and(ParameterIn::Cookie->isSpec())->toBeTrue()
        ->and(ParameterIn::Path->isExtension())->toBeFalse()
        ->and(ParameterIn::Body->isSpec())->toBeFalse()
        ->and(ParameterIn::Body->isExtension())->toBeTrue()
        ->and(ParameterIn::Querystring->isExtension())->toBeTrue()
        ->and(ParameterIn::Metadata->isExtension())->toBeTrue()
        ->and(ParameterIn::Variable->isExtension())->toBeTrue()
        ->and(ParameterIn::tryFromRaw('query'))->toBe(ParameterIn::Query)
        ->and(ParameterIn::tryFromRaw('x-body'))->toBe(ParameterIn::Body)
        ->and(ParameterIn::tryFromRaw('x-querystring'))->toBe(ParameterIn::Querystring)
        ->and(ParameterIn::tryFromRaw('unknown'))->toBeNull();

    $p = new Parameter('item', ParameterIn::Body, 'val', null, 'x-body');
    expect($p->rawIn)->toBe('x-body')
        ->and($p->isExtension())->toBeTrue();
});

it('builds Info', function (): void {
    $info = new Info('T', null, 'd', '1.0');
    expect($info->title)->toBe('T')->and($info->version)->toBe('1.0');
});

it('builds SourceDescription', function (): void {
    $s = new SourceDescription('api', '/x.yaml', SourceType::Openapi);
    expect($s->name)->toBe('api');
});

it('builds Parameter with expression value', function (): void {
    $p = new Parameter('id', ParameterIn::Query, new Expression('{$inputs.id}'));
    expect($p->name)->toBe('id')
        ->and($p->value)->toBeInstanceOf(Expression::class);
});

it('builds RequestBody with replacements', function (): void {
    $rb = new RequestBody('application/json', ['a' => 1], [
        new PayloadReplacement('/a', 2),
    ]);
    expect($rb->replacements)->toHaveCount(1)
        ->and($rb->replacements[0]->target)->toBe('/a');
});

it('builds SuccessCriterion', function (): void {
    $c = new SuccessCriterion('$response.body', '$.id != null', CriterionType::JsonPath);
    expect($c->condition)->toBe('$.id != null');
});

it('builds Reusable', function (): void {
    $r = new Reusable('$components.parameters.foo');
    expect($r->reference)->toStartWith('$components.');
});

it('stores raw Expression string', function (): void {
    $e = new Expression('{$inputs.name}');
    expect($e->raw)->toBe('{$inputs.name}');
});

it('provides optional constructor defaults for Components, Parameter, and RequestBody', function (): void {
    $components = new Components();
    expect($components->inputs)->toBe([])
        ->and($components->parameters)->toBe([])
        ->and($components->successActions)->toBe([])
        ->and($components->failureActions)->toBe([])
        ->and($components->interactions)->toBe([]);

    $parameter = new Parameter(name: 'note', value: 'x');
    expect($parameter->name)->toBe('note')
        ->and($parameter->in)->toBeNull()
        ->and($parameter->value)->toBe('x')
        ->and($parameter->rawIn)->toBeNull();

    $requestBody = new RequestBody(contentType: 'application/xml');
    expect($requestBody->contentType)->toBe('application/xml')
        ->and($requestBody->payload)->toBeNull()
        ->and($requestBody->replacements)->toBe([]);

    $emptyBody = new RequestBody();
    expect($emptyBody->contentType)->toBeNull()
        ->and($emptyBody->payload)->toBeNull()
        ->and($emptyBody->replacements)->toBe([]);
});
