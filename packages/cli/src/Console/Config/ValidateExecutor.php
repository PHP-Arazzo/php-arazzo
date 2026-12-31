<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Config;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\Warning;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Coordinates configuration resolution, source inspection, validation execution,
 * and diagnostic output rendering for `arazzo validate`.
 *
 * @internal
 */
final readonly class ValidateExecutor
{
    private ValidatePolicyResolver $policyResolver;

    public function __construct(
        ValidateConfigLoader $configLoader = new ValidateConfigLoader(),
        CliConfigLoader $unifiedLoader = new CliConfigLoader(),
    ) {
        $this->policyResolver = new ValidatePolicyResolver($configLoader, $unifiedLoader);
    }

    public function execute(InputInterface $input, OutputInterface $output, ArazzoFactory $app): int
    {
        $configOrExit = $this->policyResolver->resolve($input, $output);
        if (is_int($configOrExit)) {
            return $configOrExit;
        }

        /** @var string $file */
        $file = $input->getArgument('file');
        $docFacade = $configOrExit->document->applyDecodePolicy($app->document());

        try {
            $document = $docFacade->load($file);
        } catch (Throwable $e) {
            $output->writeln('<error>PARSE ERROR</error> '.$e->getMessage());

            return Command::FAILURE;
        }

        return $this->validateLoadedDocument($app, $document, $configOrExit, $input, $output);
    }

    private function validateLoadedDocument(
        ArazzoFactory $app,
        ArazzoDocument $document,
        CliConfig $config,
        InputInterface $input,
        OutputInterface $output,
    ): int {
        /** @var string $file */
        $file = $input->getArgument('file');
        $fetchPolicy = $config->document->fetch;
        $knownOperations = null;
        $sourceResolutions = null;

        if ((bool) $input->getOption('resolve-sources')) {
            try {
                $sources = $fetchPolicy != FetchPolicy::default() ? $app->sources()->withPolicy($fetchPolicy) : $app->sources();
                $inspection = $sources->inspectSources($document, dirname($file));
                $knownOperations = $inspection->knownOperations;
                $sourceResolutions = $inspection->resolutions;
            } catch (Throwable $e) {
                $output->writeln('<error>SOURCE RESOLUTION ERROR</error> '.$e->getMessage());

                return Command::FAILURE;
            }
        } else {
            try {
                $offlinePolicy = $fetchPolicy->withAllowedSchemes(['file']);
                $knownOperations = $app->sources()->withPolicy($offlinePolicy)->knownOperations($document, dirname($file));
            } catch (Throwable) {
                // Degrade gracefully
            }
        }

        $result = $app->document()->withValidatorPolicy($config->document->validation)->validate($document, $knownOperations, $sourceResolutions);

        if ($result->isValid()) {
            $output->writeln('<info>✔ valid</info> '.$file);
            $this->printDiagnostics($result->warnings, '<comment>Warnings:</comment>', 'yellow', $output);

            return Command::SUCCESS;
        }

        $output->writeln('<error>✘ invalid</error> '.$file);
        $this->printDiagnostics($result->errors, '<fg=red>Errors:</>', 'red', $output);
        $this->printDiagnostics($result->warnings, '<comment>Warnings:</comment>', 'yellow', $output);

        return Command::FAILURE;
    }

    /**
     * @param  list<Error|Warning>  $diagnostics
     */
    private function printDiagnostics(array $diagnostics, string $heading, string $color, OutputInterface $output): void
    {
        if ($diagnostics === []) {
            return;
        }

        $output->writeln('');
        $output->writeln($heading);
        foreach ($diagnostics as $diagnostic) {
            $output->writeln(sprintf(
                '  <fg=%s>[%s]</> %s <comment>%s</comment>',
                $color,
                $diagnostic->code,
                $diagnostic->message,
                $diagnostic->path,
            ));
        }
    }
}
