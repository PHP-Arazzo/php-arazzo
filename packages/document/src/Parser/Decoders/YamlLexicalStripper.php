<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Parser\Decoders;

/**
 * Strips YAML comments, quoted scalars, and block scalar bodies in a single
 * left-to-right lexical pass while preserving structural YAML syntax.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class YamlLexicalStripper
{
    private readonly YamlBlockScalarScanner $blockScanner;

    private readonly YamlTokenScanner $tokenScanner;

    public function __construct(
        ?YamlBlockScalarScanner $blockScanner = null,
        ?YamlTokenScanner $tokenScanner = null,
    ) {
        $this->blockScanner = $blockScanner ?? new YamlBlockScalarScanner();
        $this->tokenScanner = $tokenScanner ?? new YamlTokenScanner();
    }

    public function strip(string $source): string
    {
        $len = strlen($source);
        $pos = 0;
        $lineStart = 0;
        $flowDepth = 0;
        $canStart = true;
        $out = '';

        while ($pos < $len) {
            $char = $source[$pos];

            if (str_contains("\r\n", $char)) {
                $out .= $char;
                $pos++;
                $lineStart = $pos;
                $canStart = true;

                continue;
            }

            if (str_contains(" \t", $char)) {
                $out .= $char;
                $pos++;

                continue;
            }

            if ($char === '#' && $this->isCommentStart($source, $pos)) {
                $pos += strcspn($source, "\r\n", $pos);

                continue;
            }

            $consumed = $canStart
                ? $this->consumeNodeStart($source, $pos, $lineStart, $flowDepth)
                : null;

            if ($consumed !== null) {
                $out .= $consumed['out'];
                $pos = $consumed['pos'];
                $lineStart = $consumed['lineStart'];
                $canStart = $consumed['canStart'];

                continue;
            }

            $out .= $char;
            $flowDepth = $this->updateFlowDepth($flowDepth, $char);
            $canStart = $this->nextCanStart($source, $pos, $flowDepth, $canStart);
            $pos++;
        }

        return $out;
    }

    /**
     * @return array{out: string, pos: int, lineStart: int, canStart: bool}|null
     */
    private function consumeNodeStart(string $source, int $pos, int $lineStart, int $flowDepth): ?array
    {
        $char = $source[$pos];

        if (str_contains("'\"", $char)) {
            return [
                'out' => '""',
                'pos' => $this->tokenScanner->skipQuotedScalar($source, $pos, $char),
                'lineStart' => $lineStart,
                'canStart' => false,
            ];
        }

        if ($flowDepth === 0 && str_contains('|>', $char)) {
            $block = $this->blockScanner->trySkip($source, $pos, $lineStart);
            if ($block !== null) {
                return [
                    'out' => $block['out'],
                    'pos' => $block['pos'],
                    'lineStart' => $block['pos'],
                    'canStart' => true,
                ];
            }
        }

        if (str_contains('&!', $char)) {
            $end = $this->tokenScanner->scanPropertyToken($source, $pos, $char);

            return [
                'out' => substr($source, $pos, $end - $pos),
                'pos' => $end,
                'lineStart' => $lineStart,
                'canStart' => true,
            ];
        }

        return null;
    }

    private function isCommentStart(string $source, int $pos): bool
    {
        return $pos === 0 || str_contains(" \t\r\n", $source[$pos - 1]);
    }

    private function updateFlowDepth(int $flowDepth, string $char): int
    {
        return match ($char) {
            '[', '{' => $flowDepth + 1,
            ']', '}' => max(0, $flowDepth - 1),
            default => $flowDepth,
        };
    }

    private function nextCanStart(string $source, int $pos, int $flowDepth, bool $canStart): bool
    {
        $char = $source[$pos];

        if (str_contains('[{,', $char)) {
            return true;
        }

        if ($char === ':') {
            return $flowDepth > 0 || $this->isFollowedBySpaceOrEnd($source, $pos);
        }

        return $canStart && str_contains('-?', $char) && $this->isFollowedBySpaceOrEnd($source, $pos);
    }

    private function isFollowedBySpaceOrEnd(string $source, int $pos): bool
    {
        $next = $pos + 1;

        return $next >= strlen($source) || str_contains(" \t\r\n", $source[$next]);
    }
}
