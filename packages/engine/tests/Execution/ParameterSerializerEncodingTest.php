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

it('encodes associative objects in matrix and label path styles with rfc 3986 percent encoding', function () {
    $serializer = new ParameterSerializer();
    $color = ['R G' => '1 00', 'B' => '2 00'];

    expect($serializer->serializeValue('color', $color, 'matrix', false, 'path'))
        ->toBe(';color=R%20G,1%2000,B,2%2000')
        ->and($serializer->serializeValue('color', $color, 'matrix', true, 'path'))
        ->toBe(';R%20G=1%2000;B=2%2000')
        ->and($serializer->serializeValue('color', $color, 'label', false, 'path'))
        ->toBe('.R%20G,1%2000,B,2%2000')
        ->and($serializer->serializeValue('color', $color, 'label', true, 'path'))
        ->toBe('.R%20G=1%2000.B=2%2000');
});

it('encodes label style lists with explode true using dots', function () {
    $serializer = new ParameterSerializer();

    expect($serializer->serializeValue('color', ['hello world', 'bye world'], 'label', true, 'path'))
        ->toBe('.hello%20world.bye%20world');
});

it('keeps spaces unencoded for simple style in header location', function () {
    $serializer = new ParameterSerializer();

    expect($serializer->serializeValue('X-Test', 'hello world', 'simple', false, 'header'))
        ->toBe('hello world')
        ->and($serializer->serializeValue('X-Test', ['a b', 'c d'], 'simple', false, 'header'))
        ->toBe('a b,c d')
        ->and($serializer->serializeValue('X-Test', ['R G' => '1 00', 'B' => '2 00'], 'simple', false, 'header'))
        ->toBe('R G,1 00,B,2 00')
        ->and($serializer->serializeValue('X-Test', ['R G' => '1 00', 'B' => '2 00'], 'simple', true, 'header'))
        ->toBe('R G=1 00,B=2 00');
});
