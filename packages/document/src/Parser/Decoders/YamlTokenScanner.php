<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Parser\Decoders;

/**
 * Scans YAML quoted scalar spans and node property tokens (anchors and tags)
 * in linear time without regex backtracking.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class YamlTokenScanner
{
    public function skipQuotedScalar(string $source, int $pos, string $quote): int
    {
        return $quote === "'"
            ? $this->skipSingleQuoted($source, $pos)
            : $this->skipDoubleQuoted($source, $pos);
    }

    public function scanPropertyToken(string $source, int $pos, string $char): int
    {
        if ($char === '!' && ($source[$pos + 1] ?? '') === '<') {
            $end = $pos + 2 + strcspn($source, "> \t\r\n", $pos + 2);

            return ($source[$end] ?? '') === '>' ? $end + 1 : $end;
        }

        return $pos + 1 + strcspn($source, " \t\r\n,[]{}", $pos + 1);
    }

    private function skipSingleQuoted(string $source, int $pos): int
    {
        $len = strlen($source);
        $pos++;

        while ($pos < $len) {
            $pos += strcspn($source, "'", $pos);
            if ($pos >= $len) {
                return $len;
            }

            if (($source[$pos + 1] ?? '') !== "'") {
                return $pos + 1;
            }

            $pos += 2;
        }

        return $len;
    }

    private function skipDoubleQuoted(string $source, int $pos): int
    {
        $len = strlen($source);
        $pos++;

        while ($pos < $len) {
            $pos += strcspn($source, '"\\', $pos);
            if (($source[$pos] ?? '') === '\\') {
                $pos += 2;

                continue;
            }

            return min($len, $pos + 1);
        }

        return $len;
    }
}
