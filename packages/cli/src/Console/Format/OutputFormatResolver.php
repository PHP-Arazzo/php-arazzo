<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

use Symfony\Component\Console\Input\InputInterface;

/**
 * Facade combining `--format`/`--json` option parsing and pre-flight
 * {@see OutputFileGuard} validation.
 *
 * @internal
 */
final readonly class OutputFormatResolver
{
    public function __construct(
        private FormatOptionParser $parser = new FormatOptionParser(),
        private OutputFileGuard $guard = new OutputFileGuard(),
    ) {}

    /**
     * @param  list<string>  $allowedFormats
     */
    public function resolveAndGuard(InputInterface $input, array $allowedFormats, string $defaultFormat = 'stylish'): FormatOptionResult
    {
        $formats = $this->parser->parse($input, $allowedFormats, $defaultFormat);
        $this->guard->assertSafe($formats->files, $input);

        return $formats;
    }

    public function wantsJsonStdout(InputInterface $input): bool
    {
        return $this->parser->wantsJsonStdout($input);
    }
}
