<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Parses repeatable `-f, --format <format[=file]>` and `--json` options into a
 * validated {@see FormatOptionResult}.
 *
 * @internal
 */
final readonly class FormatOptionParser
{
    /**
     * @param  list<string>  $allowedFormats
     */
    public function parse(InputInterface $input, array $allowedFormats, string $defaultFormat = 'stylish'): FormatOptionResult
    {
        $stdout = null;
        $files = [];

        /** @var list<mixed> $rawFormats */
        $rawFormats = $input->hasOption('format') ? (array) $input->getOption('format') : [];
        foreach ($rawFormats as $raw) {
            $spec = $this->parseEntry(is_string($raw) ? $raw : '', $allowedFormats);
            if (!$spec->isStdout()) {
                $files[] = $spec;

                continue;
            }

            $stdout = $this->mergeStdout($stdout, $spec->name);
        }

        if ($input->hasOption('json') && (bool) $input->getOption('json')) {
            $stdout = $this->mergeStdout($stdout, 'json');
        }

        return new FormatOptionResult($stdout ?? $defaultFormat, $files);
    }

    public function wantsJsonStdout(InputInterface $input): bool
    {
        if ($input->hasOption('json') && (bool) $input->getOption('json')) {
            return true;
        }

        $raw = $input->hasOption('format') ? (array) $input->getOption('format') : [];
        foreach ($raw as $entry) {
            if (is_string($entry) && strtolower(trim($entry)) === 'json') {
                return true;
            }
        }

        return false;
    }

    public function isRawStdout(InputInterface $input): bool
    {
        if ($this->wantsJsonStdout($input)) {
            return true;
        }

        $raw = $input->hasOption('format') ? (array) $input->getOption('format') : [];
        foreach ($raw as $entry) {
            $item = is_string($entry) ? strtolower(trim($entry)) : '';
            if ($item !== '' && !str_contains($item, '=') && $item !== 'stylish') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $allowedFormats
     */
    private function parseEntry(string $raw, array $allowedFormats): FormatSpec
    {
        $eqPos = strpos($raw, '=');
        if ($eqPos === false) {
            $name = strtolower(trim($raw));
            $this->assertValidName($name, $raw, $allowedFormats);

            return new FormatSpec($name);
        }

        $name = strtolower(trim(substr($raw, 0, $eqPos)));
        $file = trim(substr($raw, $eqPos + 1));
        if ($name === '' || $file === '') {
            throw CliOutputException::invalidFormatFile($raw);
        }

        $this->assertValidName($name, $raw, $allowedFormats);

        return new FormatSpec($name, $this->expandHome($file));
    }

    /**
     * @param  list<string>  $allowedFormats
     */
    private function assertValidName(string $name, string $raw, array $allowedFormats): void
    {
        if ($name === '') {
            throw CliOutputException::invalidFormatFile($raw);
        }

        if (!in_array($name, $allowedFormats, true)) {
            throw CliOutputException::unknownFormat($name, $allowedFormats);
        }
    }

    private function mergeStdout(?string $current, string $incoming): string
    {
        if ($current !== null && $current !== $incoming) {
            throw CliOutputException::conflictingStdoutFormats($current, $incoming);
        }

        return $incoming;
    }

    private function expandHome(string $path): string
    {
        if (!str_starts_with($path, '~/') && $path !== '~') {
            return $path;
        }

        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            return $path;
        }

        return rtrim($home, '/\\').substr($path, 1);
    }
}
