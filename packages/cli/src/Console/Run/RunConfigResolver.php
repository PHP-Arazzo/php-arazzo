<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Config\ProtocolPolicyApplier;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\RunnerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Loads unified {@see CliConfig} for `arazzo run` and wires its document and
 * protocol policies onto {@see ArazzoFactory} and {@see RunnerInterface}.
 *
 * @internal
 */
final readonly class RunConfigResolver
{
    public function __construct(
        private CliConfigLoader $configLoader = new CliConfigLoader(),
        private ProtocolPolicyApplier $protocolApplier = new ProtocolPolicyApplier(),
    ) {}

    public function load(InputInterface $input, OutputInterface $output, bool $isJson): CliConfig
    {
        $onWarning = static function (string $message) use ($output, $isJson): void {
            if ($output instanceof ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln('<comment>'.$message.'</comment>');

                return;
            }
            if (!$isJson) {
                $output->writeln('<comment>'.$message.'</comment>');

                return;
            }
            if (defined('STDERR')) {
                @fwrite(STDERR, $message.PHP_EOL);
            }
        };

        return $this->configLoader->resolveFromInput($input, $onWarning);
    }

    public function resolveDocumentFacade(ArazzoFactory $arazzo, CliConfig $config, ?DocumentInterface $document): DocumentInterface
    {
        if ($document !== null) {
            return $document;
        }

        return $config->document
            ->applyDecodePolicy($arazzo->document())
            ->withValidatorPolicy($config->document->validation);
    }

    public function prepareRunner(RunExecutionContext $ctx, ?RunnerInterface $runner): RunnerInterface
    {
        $executionPolicy = $this->protocolApplier->buildExecutionPolicy($ctx->config, $ctx->noDeps());
        $activeRunner = $runner ?? $this->protocolApplier->applyToFactory($ctx->config, $ctx->arazzo)->runner();

        if ($runner === null || $executionPolicy != ExecutionPolicy::default()) {
            return $activeRunner->withPolicy($executionPolicy);
        }

        return $activeRunner;
    }
}
