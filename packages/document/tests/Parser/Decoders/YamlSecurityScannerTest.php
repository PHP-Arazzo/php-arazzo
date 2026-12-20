<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Parser\Decoders;

use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Document\Parser\DecodePolicy;
use Alama\Arazzo\Document\Parser\Decoders\SymfonyYamlDecoder;
use Alama\Arazzo\Document\Parser\Decoders\YamlSecurityScanner;
use Alama\Arazzo\Document\Parser\Exceptions\CustomTagsForbiddenException;
use Alama\Arazzo\Document\Parser\Exceptions\DecodeException;
use Alama\Arazzo\Document\Parser\Exceptions\DecodeLimitException;
use Alama\Arazzo\Document\Parser\Exceptions\MaxAliasesExceededException;
use Alama\Arazzo\Document\Parser\Exceptions\ObjectDeserializationForbiddenException;
use Alama\Arazzo\Document\Parser\YamlPolicy;

// S1 (R1, Secure): comment-wrapped YAML alias bomb is rejected by maxAliases policy
it('blocks comment quote wrapped alias bombs', function (): void {
    $policy = DecodePolicy::default()->withYamlPolicy(
        YamlPolicy::default()->withMaxAliases(5),
    );
    $decoder = new SymfonyYamlDecoder($policy);

    $yaml = <<<'YAML'
# '
a: &a [1,1,1,1,1,1,1,1,1,1]
b: &b [*a,*a,*a,*a,*a,*a,*a,*a,*a,*a]
c: &c [*b,*b,*b,*b,*b,*b,*b,*b,*b,*b]
# '
YAML;

    expect(fn () => $decoder->decode($yaml))
        ->toThrow(function (MaxAliasesExceededException $e): void {
            expect($e)->toBeInstanceOf(DecodeException::class)
                ->and($e)->toBeInstanceOf(DecodeLimitException::class)
                ->and($e->limit)->toBe('maxAliases')
                ->and($e->codeId)->toBe('document.yaml_limit');
        });
});

// S2 (R2, Secure): verbatim YAML custom tag !<...> is rejected
it('rejects verbatim custom tags', function (): void {
    $decoder = new SymfonyYamlDecoder(DecodePolicy::default());
    $yaml = 'a: !<tag:yaml.org,2002:php/object> "O:8:\\"stdClass\\":0:{}"'."\n";

    expect(fn () => $decoder->decode($yaml))
        ->toThrow(function (CustomTagsForbiddenException $e): void {
            expect($e)->toBeInstanceOf(DecodeException::class)
                ->and($e)->toBeInstanceOf(DecodeLimitException::class)
                ->and($e->limit)->toBe('allowCustomTags')
                ->and($e->codeId)->toBe('document.yaml_limit')
                ->and($e->getMessage())->toContain('!<tag:yaml.org,2002:php/object>');
        });
});

it('blocks alias bombs wrapped in varied comment, plain-scalar, and block-scalar quote payloads', function (string $yaml): void {
    $policy = DecodePolicy::default()->withYamlPolicy(
        YamlPolicy::default()->withMaxAliases(5),
    );
    $decoder = new SymfonyYamlDecoder($policy);

    expect(fn () => $decoder->decode($yaml))
        ->toThrow(MaxAliasesExceededException::class);
})->with([
    'double-quote comment lines' => <<<'YAML'
# "
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
# "
YAML,
    'indented single-quote comment lines' => <<<'YAML'
  # '
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
  # '
YAML,
    'inline trailing quote comments' => <<<'YAML'
x: 1 # '
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
y: 2 # '
YAML,
    'tab-preceded quote comments' => "x: 1\t# '\na: &a [1,1]\nb: &b [*a,*a,*a,*a,*a,*a]\ny: 2\t# '\n",
    'crlf quote comments' => "# '\r\na: &a [1,1]\r\nb: &b [*a,*a,*a,*a,*a,*a]\r\n# '\r\n",
    'comment quote inside flow sequence' => "[\n  # '\n  &a [1,1],\n  *a, *a, *a, *a, *a, *a\n  # '\n]\n",
    'plain scalar trailing apostrophe' => <<<'YAML'
x: foo'
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
y: bar'
YAML,
    'plain scalar space-preceded single quote' => <<<'YAML'
x: hello '
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
y: world '
YAML,
    'plain scalar space-preceded double quote' => <<<'YAML'
x: hello "
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
y: world "
YAML,
    'flow plain scalar quote' => <<<'YAML'
x: [hello ']
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
y: [world ']
YAML,
    'sequence item plain scalar quote' => <<<'YAML'
- hello '
- &a [1,1]
- [*a,*a,*a,*a,*a,*a]
- world '
YAML,
    'literal block scalar containing unmatched quote' => <<<'YAML'
dummy: |
  '
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
dummy2: |
  '
YAML,
    'folded block scalar containing unmatched double quote' => <<<'YAML'
dummy: >-
  "
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
dummy2: >-
  "
YAML,
    'explicit-indent block scalar containing unmatched quote' => <<<'YAML'
dummy: |2
  '
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
dummy2: |2
  '
YAML,
    'sequence block scalar containing unmatched quote' => <<<'YAML'
- |
  '
- &a [1,1]
- [*a,*a,*a,*a,*a,*a]
- |
  '
YAML,
    'empty block scalar under sequence mapping key' => <<<'YAML'
- a: |
  b: &b [1,1]
  c: [*b,*b,*b,*b,*b,*b]
YAML,
    'block scalar header with quote comment' => <<<'YAML'
dummy: | # '
  text
a: &a [1,1]
b: &b [*a,*a,*a,*a,*a,*a]
# '
YAML,
    'hash inside double-quoted string before aliases' => <<<'YAML'
a: &a [1,1]
b: ["# ", *a, *a, *a, *a, *a, *a]
YAML,
    'hash inside single-quoted string with escaped quote before aliases' => <<<'YAML'
a: &a [1,1]
b: ['foo ''bar'' # ', *a, *a, *a, *a, *a, *a]
YAML,
    'hash inside double-quoted string with escaped quote before aliases' => <<<'YAML'
a: &a [1,1]
b: ["foo \" # ", *a, *a, *a, *a, *a, *a]
YAML,
    'escaped trailing backslash in double-quoted string before aliases' => <<<'YAML'
a: &a [1,1]
b: ["foo \\", *a, *a, *a, *a, *a, *a]
YAML,
    'backslash before closing single quote does not escape quote' => <<<'YAML'
x: 'foo\'
a: &a [1,1]
b: [*a, *a, *a, *a, *a, *a]
y: 'bar'
YAML,
    'quoted string followed by inline quote comment' => <<<'YAML'
x: 'hello' # '
a: &a [1,1]
b: [*a, *a, *a, *a, *a, *a]
# '
YAML,
]);

it('blocks custom tags and php object tags hidden behind comment quotes', function (): void {
    $decoder = new SymfonyYamlDecoder(DecodePolicy::default());

    $hiddenCustomTag = "# '\na: !my-custom-tag value\n# '\n";
    expect(fn () => $decoder->decode($hiddenCustomTag))
        ->toThrow(CustomTagsForbiddenException::class);

    $hiddenVerbatimTag = "# '\na: !<tag:yaml.org,2002:php/object> \"O:8:\\\"stdClass\\\":0:{}\"\n# '\n";
    expect(fn () => $decoder->decode($hiddenVerbatimTag))
        ->toThrow(CustomTagsForbiddenException::class);

    $hiddenPhpObject = "# '\nobj: !php/object:O:8:\"stdClass\":0:{}\n# '\n";
    expect(fn () => $decoder->decode($hiddenPhpObject))
        ->toThrow(ObjectDeserializationForbiddenException::class);
});

it('rejects additional verbatim and custom tag syntaxes', function (string $yaml, string $expectedTag): void {
    $scanner = new YamlSecurityScanner();

    expect(fn () => $scanner->scanTags($yaml, DecodePolicy::default()))
        ->toThrow(function (CustomTagsForbiddenException $e) use ($expectedTag): void {
            expect($e->getMessage())->toContain($expectedTag);
        });
})->with([
    'verbatim php/object' => ['a: !<tag:yaml.org,2002:php/object> "O:8:\\"stdClass\\":0:{}"', '!<tag:yaml.org,2002:php/object>'],
    'verbatim php/const' => ['a: !<tag:yaml.org,2002:php/const> PHP_VERSION', '!<tag:yaml.org,2002:php/const>'],
    'verbatim custom URI' => ['a: !<tag:example.com,2026:widget> value', '!<tag:example.com,2026:widget>'],
    'verbatim local tag' => ['a: !<!local> value', '!<!local>'],
    'named tag handle' => ['a: !e!custom value', '!e!custom'],
    'non-core secondary tag' => ['a: !!custom value', '!!custom'],
    'suffixed core tag name' => ['a: !!string value', '!!string'],
]);

it('allows standard YAML 1.2 core tags in shorthand and verbatim forms during tag scan', function (string $yaml): void {
    $scanner = new YamlSecurityScanner();

    $scanner->scanTags($yaml, DecodePolicy::default());

    expect(true)->toBeTrue();
})->with([
    'shorthand core tags' => "a: !!str hello\nb: !!int 42\nc: !!float 1.5\nd: !!bool true\ne: !!null ~\nf: !!binary SGVsbG8=\n",
    'verbatim core tags' => "a: !<tag:yaml.org,2002:str> hello\nb: !<tag:yaml.org,2002:int> 42\nc: !<tag:yaml.org,2002:null> ~\n",
]);

it('does not falsely flag legitimate quoted strings, block scalars, URLs, or apostrophes', function (): void {
    $policy = DecodePolicy::default()->withYamlPolicy(
        YamlPolicy::default()->withMaxAliases(2),
    );
    $decoder = new SymfonyYamlDecoder($policy);

    $yaml = <<<'YAML'
info:
  title: Bob's API
  description: Alice's workflow
  notes: |
    Don't treat *alias1 *alias2 *alias3 or !custom or !<tag:example.com,2026:x> as active YAML.
    Also ignore unmatched ' and " inside block scalars.
  folded: >
    Quoted *a *b *c and !php/object inside folded block scalar.
  multilineSingle: 'contains *a *b *c
    and !custom and !<tag:example.com,2026:y>'
  multilineDouble: "contains *a *b *c
    and !php/object and \"!custom\""
  url: https://example.com/openapi.yaml#/paths/~1pets/get
  condition: $statusCode != 200
  nonSpecific: ! "123"
  jsonLike: {"a":"!not-a-tag", "b":"*not-an-alias"}
YAML;

    $decoded = $decoder->decode($yaml);

    expect($decoded)->toBeArray()
        ->and($decoded['info']['title'])->toBe("Bob's API")
        ->and($decoded['info']['description'])->toBe("Alice's workflow")
        ->and($decoded['info']['url'])->toBe('https://example.com/openapi.yaml#/paths/~1pets/get')
        ->and($decoded['info']['condition'])->toBe('$statusCode != 200')
        ->and($decoded['info']['nonSpecific'])->toBe('123')
        ->and($decoded['info']['jsonLike'])->toBe(['a' => '!not-a-tag', 'b' => '*not-an-alias']);
});

// S3 (R3, Usable): YamlSecurityScanner accepts !important and *bold* inside YAML block scalars
it('allows bang and asterisk tokens inside block scalars', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.0
info:
  title: Demo
  version: "1.0"
  summary: >
    Use *bold* and !important in folded descriptions.
  description: |
    Note: !important *bold*
sourceDescriptions:
  - name: api
    url: https://example.com/openapi.yaml
    type: openapi
workflows:
  - workflowId: demo
    steps:
      - stepId: first
        operationId: getDemo
YAML;

    $document = Document::make()->loadFromYaml($yaml);

    expect($document->info->title)->toBe('Demo')
        ->and($document->info->description)->toContain('!important *bold*')
        ->and($document->info->summary)->toContain('*bold* and !important');
});
