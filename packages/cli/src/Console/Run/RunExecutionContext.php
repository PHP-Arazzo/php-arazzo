<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Console\Format\FormatOptionResult;
use Alama\Arazzo\Cli\Enum\CliProfile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cohesive per-invocation context passed across `arazzo run` collaborators.
 *
 * @internal
 */
final readonly class RunExecutionContext
{
    public bool $isJson;

    public function __construct(
        public InputInterface $input,
        public OutputInterface $output,
        public ArazzoFactory $arazzo,
        public CliConfig $config,
        public FormatOptionResult $formats = new FormatOptionResult('stylish'),
    ) {
        $this->isJson = $formats->isJsonStdout();
    }

    public function file(): string
    {
        /** @var string */
        return $this->input->getArgument('file');
    }

    public function stepId(): ?string
    {
        /** @var string|null */
        return $this->input->getOption('step');
    }

    public function workflowId(): ?string
    {
        /** @var string|null */
        return $this->input->getOption('workflow');
    }

    public function noDeps(): bool
    {
        return (bool) $this->input->getOption('no-deps') || $this->config->runtime->execution->noDeps;
    }

    public function usageExit(): int
    {
        return $this->config->profile === CliProfile::Ci ? Command::INVALID : Command::FAILURE;
    }
}
