<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Command;

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Console\Config\ValidateConfigLoader;
use Alama\Arazzo\Cli\Console\Config\ValidateExecutor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'validate', description: 'Parse and validate an Arazzo document')]
final class ValidateCommand extends Command
{
    private readonly ValidateExecutor $executor;

    public function __construct(
        ValidateConfigLoader $configLoader = new ValidateConfigLoader(),
        private readonly ?ArazzoFactory $arazzo = null,
        CliConfigLoader $unifiedLoader = new CliConfigLoader(),
    ) {
        parent::__construct();
        $this->executor = new ValidateExecutor($configLoader, $unifiedLoader);
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to an Arazzo YAML/JSON document')
            ->addOption(
                'severity',
                's',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Override rule severity in format <code>:<warn|warning|error|err>',
            )
            ->addOption(
                'disable-rule',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Disable one or more validator rules by code',
            )
            ->addOption(
                'enable-rule',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Enable one or more validator rules by code (overrides config)',
            )
            ->addOption(
                'strict',
                null,
                InputOption::VALUE_NONE,
                'Enable strict validation mode',
            )
            ->addOption(
                'no-strict',
                null,
                InputOption::VALUE_NONE,
                'Disable strict validation mode',
            )
            ->addOption(
                'conformance',
                null,
                InputOption::VALUE_NONE,
                'Enforce strict Arazzo specification conformance (reject beyond-spec extensions)',
            )
            ->addOption(
                'config',
                'c',
                InputOption::VALUE_REQUIRED,
                'Path to configuration file (.php, .yaml, .yml, .json)',
            )
            ->addOption(
                'profile',
                null,
                InputOption::VALUE_REQUIRED,
                'Built-in policy preset (strict, local, ci)',
            )
            ->addOption(
                'policy',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Override policy setting (<section>.<field>=<value>)',
            )
            ->addOption(
                'no-php-config',
                null,
                InputOption::VALUE_NONE,
                'Disable execution of PHP configuration files',
            )
            ->addOption(
                'resolve-sources',
                null,
                InputOption::VALUE_NONE,
                'Fetch and validate reachability, parseability and declared type of all source descriptions',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->executor->execute($input, $output, $this->arazzo ?? Arazzo::make());
    }
}
