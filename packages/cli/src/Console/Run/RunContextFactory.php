<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Console\Format\CliOutputWriter;
use Alama\Arazzo\Cli\Exceptions\CliException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds a validated {@see RunExecutionContext} (resolving formats, checking
 * output file guards, and loading config) or renders usage/config exit code 2.
 *
 * @internal
 */
final readonly class RunContextFactory
{
    public function __construct(
        private RunConfigResolver $configResolver = new RunConfigResolver(),
        private CliOutputWriter $outputWriter = new CliOutputWriter(),
        private RunOutputEmitter $emitter = new RunOutputEmitter(),
    ) {}

    public function create(InputInterface $input, OutputInterface $output, ArazzoFactory $arazzo): RunExecutionContext|int
    {
        $wantsJson = $this->outputWriter->wantsJsonStdout($input);

        try {
            $formats = $this->outputWriter->resolveAndGuard($input);
            $config = $this->configResolver->load($input, $output, $formats->stdoutFormat !== 'stylish');
        } catch (CliException $exception) {
            return $this->emitter->emitCliFailure($input, $output, $exception, $wantsJson);
        }

        return new RunExecutionContext($input, $output, $arazzo, $config, $formats);
    }

    public function configResolver(): RunConfigResolver
    {
        return $this->configResolver;
    }
}
