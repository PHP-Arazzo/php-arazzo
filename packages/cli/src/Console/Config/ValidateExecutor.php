<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Config;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Console\Format\CliOutputWriter;
use Alama\Arazzo\Cli\Console\Format\CliReportFactory;
use Alama\Arazzo\Cli\Console\Format\FormatOptionResult;
use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Coordinates configuration resolution, source inspection, validation execution,
 * and multi-format report rendering for `arazzo validate`.
 *
 * @internal
 */
final readonly class ValidateExecutor
{
    private ValidatePolicyResolver $policyResolver;

    public function __construct(
        CliConfigLoader $unifiedLoader = new CliConfigLoader(),
        private CliOutputWriter $outputWriter = new CliOutputWriter(),
    ) {
        $this->policyResolver = new ValidatePolicyResolver($unifiedLoader);
    }

    public function execute(InputInterface $input, OutputInterface $output, ArazzoFactory $app): int
    {
        /** @var string $file */
        $file = $input->getArgument('file');
        $wantsJson = $this->outputWriter->wantsJsonStdout($input);

        try {
            $formats = $this->outputWriter->resolveAndGuard($input);
        } catch (CliOutputException $e) {
            $this->emitFailure($output, $file, $e->codeId, $e->getMessage(), $wantsJson);

            return Command::INVALID;
        }

        $configOrExit = $this->policyResolver->resolve($input, $output);
        if (is_int($configOrExit)) {
            return $configOrExit;
        }

        try {
            $document = $configOrExit->document->applyDecodePolicy($app->document())->load($file);
        } catch (Throwable $e) {
            $this->emitFailure($output, $file, 'validation.parse_error', $e->getMessage(), $formats->isJsonStdout());

            return Command::FAILURE;
        }

        return $this->validateLoaded($app, $document, $configOrExit, $input, [$output, $formats]);
    }

    /**
     * @param  array{0: OutputInterface, 1: FormatOptionResult}  $renderTarget
     */
    private function validateLoaded(
        ArazzoFactory $app,
        ArazzoDocument $document,
        CliConfig $config,
        InputInterface $input,
        array $renderTarget,
    ): int {
        /** @var string $file */
        $file = $input->getArgument('file');
        [$output, $formats] = $renderTarget;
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
                $this->emitFailure($output, $file, 'validation.source_resolution_error', $e->getMessage(), $formats->isJsonStdout());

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

        try {
            $this->outputWriter->emit($output, $formats, CliReportFactory::forValidation($file, $result));
        } catch (CliOutputException $e) {
            $this->emitFailure($output, $file, $e->codeId, $e->getMessage(), $formats->isJsonStdout());

            return Command::INVALID;
        }

        return $result->isValid() ? Command::SUCCESS : Command::FAILURE;
    }

    private function emitFailure(OutputInterface $output, string $file, string $code, string $message, bool $isJson): void
    {
        $this->outputWriter->emitSingle(
            $output,
            $isJson ? 'json' : 'stylish',
            CliReportFactory::forValidationFailure($file, $code, $message),
        );
    }
}
