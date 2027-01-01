<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Shared XML and Markdown escaping helpers for CLI report formatters.
 *
 * @internal
 */
final readonly class ReportEscaper
{
    public static function xmlAttr(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function xmlText(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    }

    public static function markdownCell(string $value): string
    {
        return str_replace(['|', "\r\n", "\r", "\n"], ['\|', ' ', ' ', ' '], $value);
    }
}
