<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Config;

use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Console\Format\CliOutputWriter;
use Alama\Arazzo\Cli\Console\Format\CliReportFactory;
use Alama\Arazzo\Cli\Console\Format\FormatOptionParser;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Resolves unified CLI configuration (`--config`, `--profile`, `--policy`,
 * `--no-php-config`) for `arazzo validate`.
 *
 * @internal
 */
final readonly class ValidatePolicyResolver
{
    public function __construct(
        private CliConfigLoader $unifiedLoader = new CliConfigLoader(),
    ) {}

    public function resolve(InputInterface $input, OutputInterface $output): CliConfig|int
    {
        $writer = new CliOutputWriter();
        $parser = new FormatOptionParser();
        $isRawStdout = $parser->isRawStdout($input);

        $onWarning = static function (string $message) use ($output, $isRawStdout): void {
            if ($output instanceof ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln('<comment>'.$message.'</comment>');

                return;
            }
            if (!$isRawStdout) {
                $output->writeln('<comment>'.$message.'</comment>');

                return;
            }
            if (defined('STDERR')) {
                @fwrite(STDERR, $message.PHP_EOL);
            }
        };

        try {
            return $this->unifiedLoader->resolveFromInput($input, $onWarning);
        } catch (CliConfigException $e) {
            $rawFile = $input->hasArgument('file') ? $input->getArgument('file') : '';
            $file = is_string($rawFile) ? $rawFile : '';
            $format = $parser->wantsJsonStdout($input) ? 'json' : 'stylish';
            $writer->emitSingle($output, $format, CliReportFactory::forValidationFailure($file, $e->codeId, $e->getMessage()));

            return Command::INVALID;
        }
    }
}
