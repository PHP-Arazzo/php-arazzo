<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console;

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Console\Command\ExplainCommand;
use Alama\Arazzo\Cli\Console\Command\ListWorkflowsCommand;
use Alama\Arazzo\Cli\Console\Command\RenderCommand;
use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Cli\Console\Command\ValidateCommand;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class Application extends SymfonyApplication
{
    private readonly ArazzoFactory $arazzo;

    public function __construct(?ArazzoFactory $arazzo = null)
    {
        parent::__construct('arazzo', '1.0.0-alpha');

        $this->arazzo = $arazzo ?? Arazzo::create();

        $this->getDefinition()->addOptions([
            new InputOption('--working-dir', '-d', InputOption::VALUE_REQUIRED, 'If specified, use the given directory as working directory.'),
        ]);

        $this->addCommands([
            new ValidateCommand(arazzo: $this->arazzo),
            new ListWorkflowsCommand(arazzo: $this->arazzo),
            new ExplainCommand(arazzo: $this->arazzo),
            new RunCommand(arazzo: $this->arazzo),
            new RenderCommand(arazzo: $this->arazzo),
        ]);
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        $workingDir = $input->getParameterOption(['--working-dir', '-d'], null, true);

        if (is_string($workingDir)) {
            if ($workingDir === '' || !is_dir($workingDir)) {
                $output->writeln('<error>Working directory not found: '.$workingDir.'</error>');

                return Command::FAILURE;
            }

            if (!@chdir($workingDir)) {
                $output->writeln('<error>Unable to change working directory to: '.$workingDir.'</error>');

                return Command::FAILURE;
            }
        }

        return parent::doRun($input, $output);
    }
}
