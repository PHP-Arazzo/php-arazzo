<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Normalizer;

use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoField;
use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoMethod;
use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoParser;
use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoService;
use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoTokenizer;
use InvalidArgumentException;

if (!\function_exists(__NAMESPACE__.'\\calcProtoContent')) {
    function calcProtoContent(): string
    {
        return file_get_contents(__DIR__.'/../Fixtures/calculator.proto') ?: '';
    }
}

it('parses the package, services, methods, and messages of a .proto document', function (): void {
    $doc = (new ProtoParser())->parse(calcProtoContent());

    expect($doc->package)->toBe('demo.calculator');
    expect(array_map(static fn (ProtoService $s): string => $s->name, $doc->services))->toBe(['CalculatorService']);

    $service = $doc->services[0];
    expect(array_map(static fn (ProtoMethod $m): string => $m->name, $service->methods))->toBe(['Add', 'Divide', 'Ping']);

    $add = $service->methods[0];
    expect($add)->toBeInstanceOf(ProtoMethod::class);
    expect($add->requestType)->toBe('AddRequest');
    expect($add->responseType)->toBe('AddResponse');
    expect($add->requestStreaming)->toBeFalse();
    expect($add->responseStreaming)->toBeFalse();

    expect(array_keys($doc->messages))->toBe(['AddRequest', 'AddResponse', 'DivideRequest', 'DivideResponse']);

    $addRequest = $doc->messages['AddRequest'];
    expect(array_map(static fn (ProtoField $f): string => $f->name, $addRequest))->toBe(['a', 'b']);
    expect($addRequest[0]->type)->toBe('int32');
    expect($addRequest[0]->number)->toBe(1);
    expect($addRequest[1]->repeated)->toBeFalse();
});

it('tolerates comments, imports, options, and enums around the declarations', function (): void {
    $doc = (new ProtoParser())->parse(calcProtoContent());

    expect($doc->package)->toBe('demo.calculator');
    expect(count($doc->services))->toBe(1);
    expect(count($doc->messages))->toBe(4);
});

it('records streaming on rpc methods', function (): void {
    $proto = <<<'PROTO'
    syntax = "proto3";

    service Chat {
      rpc Talk (stream Request) returns (stream Response);
    }

    message Request { string text = 1; }
    message Response { string text = 1; }
    PROTO;

    $doc = (new ProtoParser())->parse($proto);

    expect($doc->services[0]->methods[0]->requestStreaming)->toBeTrue();
    expect($doc->services[0]->methods[0]->responseStreaming)->toBeTrue();
});

it('throws when the content is not a proto3 document', function (): void {
    (new ProtoParser())->parse('this is not a proto file at all');
})->throws(InvalidArgumentException::class, 'proto3');

it('throws for a proto2 syntax header', function (): void {
    (new ProtoParser())->parse("syntax = \"proto2\";\npackage stale;\nservice Old { rpc Run (In) returns (Out); }\nmessage In { string x = 1; }\nmessage Out { string y = 1; }");
})->throws(InvalidArgumentException::class, 'proto3');

it('handles comments, repeated fields, field options, nested blocks, service options, and unknown declarations', function (): void {
    $proto = <<<'PROTO'
    /* leading block comment */
    syntax = 'proto3';
    ;
    package demo.v1;
    import "google/protobuf/empty.proto";
    option (custom) = { nested: "v" / 2 };
    enum Kind { KIND_UNSPECIFIED = 0; }
    unknown_decl foo = 1;
    extend { body { inner } }
    service Echo {
      ;
      option (svc_opt) = true;
      rpc Send (demo.v1.Req) returns (demo.v1.Resp) { option (opt) = { a: 1 }; };
    }
    message Req {
      ;
      repeated string tags = 1 [deprecated = true];
      map<string, int32> labels = 2;
      reserved 10;
      message Nested { string inner = 1; { nested } }
      oneof choice { string a = 3; }
    }
    // trailing comment without newline
    PROTO;

    $doc = (new ProtoParser())->parse($proto);

    expect($doc->package)->toBe('demo.v1')
        ->and($doc->services)->toHaveCount(1)
        ->and($doc->services[0]->methods[0]->name)->toBe('Send')
        ->and($doc->messages['Req'])->toHaveCount(1)
        ->and($doc->messages['Req'][0]->name)->toBe('tags')
        ->and($doc->messages['Req'][0]->repeated)->toBeTrue();
});

it('rejects malformed tokens for expected word, symbol, string, and field number', function (): void {
    $parser = new ProtoParser();

    expect(fn () => $parser->parse('123'))->toThrow(InvalidArgumentException::class, 'Expected syntax')
        ->and(fn () => $parser->parse('syntax "proto3";'))->toThrow(InvalidArgumentException::class, "Expected '='")
        ->and(fn () => $parser->parse('syntax = 123;'))->toThrow(InvalidArgumentException::class, 'Expected a string literal')
        ->and(fn () => $parser->parse('syntax = "proto3"; message M { string x = nope; }'))->toThrow(InvalidArgumentException::class, 'Expected a field number');
});

test('it_parses_rpc_option_blocks_optional_fields_nested_enums_and_leading_dot_types', function (): void {
    $proto = <<<'PROTO'
    syntax = "proto3";

    package demo.v1;

    import "google/protobuf/empty.proto";

    option (doc) = "Escaped \"quotes\" and trailing backslash \\";

    extend google.protobuf.MethodOptions {
      optional string scope = 50001;
    }

    service ItemService {
      option (google.api.default_host) = "items.example";

      rpc Get (Req) returns (.google.protobuf.Empty) {
        option deprecated = true;
        option (google.api.http) = {
          get: "/v1/items/{id}"
        };
      }

      rpc Create (.demo.v1.Req) returns (Resp) {
        option (description) = "Create \"item\"";
      };

      rpc Ping (.google.protobuf.Empty) returns (.google.protobuf.Empty);
    }

    message Req {
      enum Status {
        STATUS_UNSPECIFIED = 0;
        ACTIVE = 1;
      }

      optional string tag = 1;
      Status status = 2;
      .google.protobuf.Empty marker = 3;
      optional .demo.v1.Resp previous = 4;
    }

    message Resp {
      string id = 1 [
        (google.api.field_behavior) = REQUIRED,
        (custom) = { tags: ["a", "b"] }
      ];
    }
    PROTO;

    $doc = (new ProtoParser())->parse($proto);

    expect($doc->package)->toBe('demo.v1')
        ->and($doc->services)->toHaveCount(1);

    $service = $doc->services[0];
    expect($service->name)->toBe('ItemService')
        ->and($service->package)->toBe('demo.v1')
        ->and(array_map(static fn (ProtoMethod $m): string => $m->name, $service->methods))->toBe(['Get', 'Create', 'Ping'])
        ->and($service->methods[0]->requestType)->toBe('Req')
        ->and($service->methods[0]->responseType)->toBe('.google.protobuf.Empty')
        ->and($service->methods[1]->requestType)->toBe('.demo.v1.Req')
        ->and($service->methods[1]->responseType)->toBe('Resp')
        ->and($service->methodReference($service->methods[0]))->toBe('demo.v1.ItemService/Get')
        ->and($service->methodReference($service->methods[0], ''))->toBe('ItemService/Get');

    expect($doc->messages)->toHaveKeys(['Req', 'Resp'])
        ->and(array_map(static fn (ProtoField $f): string => $f->name, $doc->messages['Req']))->toBe(['tag', 'status', 'marker', 'previous'])
        ->and($doc->messages['Req'][0]->type)->toBe('string')
        ->and($doc->messages['Req'][0]->number)->toBe(1)
        ->and($doc->messages['Req'][2]->type)->toBe('.google.protobuf.Empty')
        ->and($doc->messages['Req'][3]->type)->toBe('.demo.v1.Resp')
        ->and($doc->messageFields('.demo.v1.Req'))->toHaveCount(4)
        ->and($doc->messageFields('demo.v1.Req'))->toHaveCount(4);
});

it('tokenizes backslash-escaped quotes and backslashes inside string literals', function (): void {
    $tokens = ProtoTokenizer::tokenize('option a = "hello \"world\""; option b = \'it\\\'s\'; option c = "path\\\\";');

    $strings = array_values(array_map(
        static fn (array $t): string => (string) $t[1],
        array_filter($tokens, static fn (array $t): bool => $t[0] === 'string'),
    ));

    expect($strings)->toBe([
        'hello "world"',
        "it's",
        'path\\',
    ]);
});

it('builds unqualified method references when no package is declared', function (): void {
    $proto = <<<'PROTO'
    syntax = "proto3";

    service Echo {
      rpc Send (Req) returns (Resp);
    }

    message Req { string msg = 1; }
    message Resp { string msg = 1; }
    PROTO;

    $doc = (new ProtoParser())->parse($proto);
    $service = $doc->services[0];

    expect($doc->package)->toBe('')
        ->and($service->methodReference($service->methods[0]))->toBe('Echo/Send');
});
