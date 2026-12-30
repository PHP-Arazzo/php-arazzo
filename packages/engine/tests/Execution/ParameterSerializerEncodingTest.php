<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Engine\Execution;

use Alama\Arazzo\Engine\Execution\ParameterSerializer;

it('encodes matrix style path parameters with rfc 3986 percent encoding', function () {
    $serializer = new ParameterSerializer();

    expect($serializer->serializeValue('color', 'hello world', 'matrix', false, 'path'))
        ->toBe(';color=hello%20world')
        ->and($serializer->serializeValue('color', ['hello world', 'bye world'], 'matrix', false, 'path'))
        ->toBe(';color=hello%20world,bye%20world')
        ->and($serializer->serializeValue('color', ['hello world', 'bye world'], 'matrix', true, 'path'))
        ->toBe(';color=hello%20world;color=bye%20world');
});

it('encodes label style path parameters with rfc 3986 percent encoding', function () {
    $serializer = new ParameterSerializer();

    expect($serializer->serializeValue('color', 'hello world', 'label', false, 'path'))
        ->toBe('.hello%20world')
        ->and($serializer->serializeValue('color', ['hello world', 'bye world'], 'label', false, 'path'))
        ->toBe('.hello%20world,bye%20world');
});

it('encodes simple path values with %20 while keeping query form encoding compliant', function () {
    $serializer = new ParameterSerializer();

    expect($serializer->serialize('path', ['q' => []], ['q' => 'hello world']))
        ->toBe(['q' => 'hello%20world'])
        ->and($serializer->serialize('path', ['q' => []], ['q' => ['a b', 'c d']]))
        ->toBe(['q' => 'a%20b,c%20d'])
        ->and($serializer->serialize('query', ['q' => []], ['q' => 'hello world']))
        ->toBe(['q' => 'q=hello+world']);
});
