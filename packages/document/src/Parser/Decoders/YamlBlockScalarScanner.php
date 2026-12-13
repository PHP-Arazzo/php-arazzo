<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Parser\Decoders;

/**
 * Recognizes YAML block scalar headers (| / >) and strips their indented body lines
 * while preserving line breaks so subsequent structural indentation remains intact.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class YamlBlockScalarScanner
{
    private const HEADER_PATTERN = '/\G[|>](?:[+-]([1-9])?|([1-9])[+-]?)?[ \t]*(?:#[^\r\n]*)?(\r\n|\r|\n|$)/';

    /**
     * @return array{out: string, pos: int}|null
     */
    public function trySkip(string $source, int $pos, int $lineStart): ?array
    {
        if (preg_match(self::HEADER_PATTERN, $source, $match, 0, $pos) !== 1) {
            return null;
        }

        $afterHeader = $pos + strlen($match[0]);
        $newline = $match[3];

        if ($newline === '') {
            return ['out' => '', 'pos' => $afterHeader];
        }

        $parentIndent = $this->computeParentIndent(substr($source, $lineStart, $pos - $lineStart));
        $bodyIndent = $this->resolveInitialBodyIndent($match, $parentIndent);
        $body = $this->consumeBody($source, $afterHeader, $parentIndent, $bodyIndent);

        return [
            'out' => $newline.$body['out'],
            'pos' => $body['pos'],
        ];
    }

    /**
     * @param  array<int, string>  $match
     */
    private function resolveInitialBodyIndent(array $match, int $parentIndent): ?int
    {
        $explicit = $match[1] !== '' ? $match[1] : $match[2];

        if ($explicit === '') {
            return null;
        }

        return max(0, $parentIndent) + (int) $explicit;
    }

    /**
     * @return array{out: string, pos: int}
     */
    private function consumeBody(string $source, int $pos, int $parentIndent, ?int $bodyIndent): array
    {
        $len = strlen($source);
        $out = '';

        while ($pos < $len) {
            $lineEnd = $this->findLineEnd($source, $pos, $len);
            $line = substr($source, $pos, $lineEnd['contentEnd'] - $pos);

            if (trim($line, " \t") === '') {
                $out .= $lineEnd['newline'];
                $pos = $lineEnd['nextPos'];

                continue;
            }

            $indent = $this->countLeadingSpaces($line);
            $bodyIndent = $this->advanceBodyIndent($indent, $parentIndent, $bodyIndent);
            if ($bodyIndent === null) {
                break;
            }

            $out .= $lineEnd['newline'];
            $pos = $lineEnd['nextPos'];
        }

        return ['out' => $out, 'pos' => $pos];
    }

    private function advanceBodyIndent(int $indent, int $parentIndent, ?int $bodyIndent): ?int
    {
        if ($bodyIndent === null) {
            return $indent > $parentIndent ? $indent : null;
        }

        return $indent >= $bodyIndent ? $bodyIndent : null;
    }

    private function computeParentIndent(string $prefix): int
    {
        if (trim($prefix, " \t") === '') {
            return -1;
        }

        $indent = $this->countLeadingSpaces($prefix);
        $rest = substr($prefix, $indent);

        while (preg_match('/^-([ \t]+)(.*)$/', $rest, $match) === 1) {
            $afterDash = $match[2];
            if (!$this->dashIntroducesNestedBlock($afterDash)) {
                break;
            }
            $indent += 1 + strlen($match[1]);
            $rest = $afterDash;
        }

        return $indent;
    }

    private function dashIntroducesNestedBlock(string $afterDash): bool
    {
        return str_starts_with($afterDash, '- ')
            || str_starts_with($afterDash, "-\t")
            || str_contains($afterDash, ':');
    }

    /**
     * @return array{contentEnd: int, newline: string, nextPos: int}
     */
    private function findLineEnd(string $source, int $pos, int $len): array
    {
        $contentEnd = $pos;
        while ($contentEnd < $len && $source[$contentEnd] !== "\n" && $source[$contentEnd] !== "\r") {
            $contentEnd++;
        }

        if ($contentEnd >= $len) {
            return ['contentEnd' => $contentEnd, 'newline' => '', 'nextPos' => $len];
        }

        if ($source[$contentEnd] === "\r" && $contentEnd + 1 < $len && $source[$contentEnd + 1] === "\n") {
            return ['contentEnd' => $contentEnd, 'newline' => "\r\n", 'nextPos' => $contentEnd + 2];
        }

        return ['contentEnd' => $contentEnd, 'newline' => $source[$contentEnd], 'nextPos' => $contentEnd + 1];
    }

    private function countLeadingSpaces(string $line): int
    {
        $indent = 0;
        $len = strlen($line);

        while ($indent < $len && $line[$indent] === ' ') {
            $indent++;
        }

        return $indent;
    }
}
