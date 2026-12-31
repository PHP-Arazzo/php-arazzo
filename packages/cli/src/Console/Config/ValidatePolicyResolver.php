<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Config;

use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Resolves unified CLI configuration and applies validation-specific CLI flag
 * overrides (`--disable-rule`, `--enable-rule`, `--strict`, `--no-strict`,
 * `--conformance`, `--severity`) for `arazzo validate`.
 *
 * @internal
 */
final readonly class ValidatePolicyResolver
{
    public function __construct(
        private ValidateConfigLoader $configLoader = new ValidateConfigLoader(),
        private CliConfigLoader $unifiedLoader = new CliConfigLoader(),
    ) {}

    public function resolve(InputInterface $input, OutputInterface $output): CliConfig|int
    {
        $configOrExit = $this->loadCliConfig($input, $output);
        if (is_int($configOrExit)) {
            return $configOrExit;
        }

        $policyOrExit = $this->applyFlags($input, $configOrExit->document->validation, $output);
        if (is_int($policyOrExit)) {
            return $policyOrExit;
        }

        return $configOrExit->withDocument($configOrExit->document->withValidation($policyOrExit));
    }

    private function loadCliConfig(InputInterface $input, OutputInterface $output): CliConfig|int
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

    private function applyFlags(InputInterface $input, ValidatorPolicy $policy, OutputInterface $output): ValidatorPolicy|int
    {
        /** @var list<string> $disableRules */
        $disableRules = (array) $input->getOption('disable-rule');
        if ($disableRules !== []) {
            $policy = $policy->withDisabled(...$disableRules);
        }

        /** @var list<string> $enableRules */
        $enableRules = (array) $input->getOption('enable-rule');
        if ($enableRules !== []) {
            $policy = $policy->withEnabled(...$enableRules);
        }

        if ((bool) $input->getOption('no-strict')) {
            $policy = $policy->withStrict(false);
        } elseif ((bool) $input->getOption('strict')) {
            $policy = $policy->withStrict(true);
        }

        if ((bool) $input->getOption('conformance')) {
            $policy = $policy->withConformance(true);
        }

        return $this->applySeverityFlags($input, $policy, $output);
    }

    private function applySeverityFlags(InputInterface $input, ValidatorPolicy $policy, OutputInterface $output): ValidatorPolicy|int
    {
        /** @var list<string> $severities */
        $severities = (array) $input->getOption('severity');
        foreach ($severities as $spec) {
            $parts = explode(':', $spec, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
                $output->writeln(sprintf("<error>Invalid severity option '%s'. Expected format <code>:<warn|warning|error|err></error>", $spec));

                return Command::INVALID;
            }

            $severity = $this->configLoader->parseSeverityLevel($parts[1]);
            if ($severity === null) {
                $output->writeln(sprintf("<error>Invalid severity option '%s'. Level must be 'warn', 'warning', 'err', or 'error'.</error>", $spec));

                return Command::INVALID;
            }

            $policy = $policy->withSeverity(trim($parts[0]), $severity);
        }

        return $policy;
    }
}
