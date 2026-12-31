<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Config;

use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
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
        $onWarning = static function (string $message) use ($output): void {
            if ($output instanceof ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln('<comment>'.$message.'</comment>');

                return;
            }
            $output->writeln('<comment>'.$message.'</comment>');
        };

        try {
            return $this->unifiedLoader->withDiscoverLegacy(false)->resolveFromInput($input, $onWarning);
        } catch (CliConfigException $e) {
            $output->writeln('<error>CONFIG ERROR</error> '.$e->getMessage());

            return Command::INVALID;
        }
    }
}
