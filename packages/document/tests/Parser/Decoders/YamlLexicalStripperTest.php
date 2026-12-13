<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Parser\Decoders;

use Alama\Arazzo\Document\Parser\Decoders\YamlBlockScalarScanner;
use Alama\Arazzo\Document\Parser\Decoders\YamlLexicalStripper;

it('strips comments, quoted scalars, and block scalars while preserving structural tokens', function (): void {
    $stripper = new YamlLexicalStripper();

    $yaml = "# 'comment\na: &anc [1, \"# not comment\", 'it''s'] # \"trailing\nb: *anc\n";
    $clean = $stripper->strip($yaml);

    expect($clean)->toBe("\na: &anc [1, \"\", \"\"] \nb: *anc\n");
});

it('handles unterminated quotes, trailing escapes, and unclosed verbatim tags without looping', function (): void {
    $stripper = new YamlLexicalStripper();

    expect($stripper->strip("a: 'unterminated"))->toBe('a: ""')
        ->and($stripper->strip("a: 'ends-escaped''"))->toBe('a: ""')
        ->and($stripper->strip('a: "unterminated'))->toBe('a: ""')
        ->and($stripper->strip('a: "ends-with-slash\\'))->toBe('a: ""')
        ->and($stripper->strip('a: !<tag:example.com/unclosed val'))->toBe('a: !<tag:example.com/unclosed val')
        ->and($stripper->strip('a:'))->toBe('a:')
        ->and($stripper->strip("? 'explicit-key'\n: 'value'\n"))->toBe("? \"\"\n: \"\"\n")
        ->and($stripper->strip("a: |foo\nb: *anc\n"))->toBe("a: |foo\nb: *anc\n");
});

it('handles block scalar headers at EOF, chomp-before-indent, blank lines, CRLF, root, and nested sequences', function (): void {
    $stripper = new YamlLexicalStripper();
    $blockScanner = new YamlBlockScalarScanner();

    expect($blockScanner->trySkip('a: |foo', 3, 0))->toBeNull()
        ->and($stripper->strip('a: |'))->toBe('a: ')
        ->and($stripper->strip("|\n  line 1\n  line 2"))->toBe("\n\n")
        ->and($stripper->strip("a: |-2\r\n  'line 1\r\n\r\n  line 2\r\nb: *anc\r\n"))->toBe("a: \r\n\r\n\r\n\r\nb: *anc\r\n")
        ->and($stripper->strip("- - |\n    'quoted\n  - *anc\n"))->toBe("- - \n\n  - *anc\n");
});
