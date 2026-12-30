<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Command;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Console\DocumentLoader;
use Alama\Arazzo\Cli\Renderer\Renderer;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'render', description: 'Render an Arazzo document as Markdown docs or a Mermaid flowchart')]
final class RenderCommand extends Command
{
    public function __construct(
        private readonly ?ArazzoFactory $arazzo = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to an Arazzo YAML/JSON document')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: markdown or mermaid', 'markdown')
            ->addOption('workflow', 'w', InputOption::VALUE_REQUIRED, 'Restrict Mermaid output to one workflowId')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Write to file instead of stdout');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $file */
        $file = $input->getArgument('file');

        $document = DocumentLoader::load($this->arazzo, $file, $output);
        if ($document === null) {
            return Command::FAILURE;
        }

        $format = $this->resolveFormat($input);

        $content = $this->resolveContent($document, $format, $input);
        if ($content === null) {
            $output->writeln("<error>unknown format</error> '{$format}' (expected markdown|mermaid)");

            return Command::FAILURE;
        }

        $workflowRejection = $this->rejectUnknownWorkflow($document, $this->resolveWorkflow($input), $output);
        if ($workflowRejection !== null) {
            return $workflowRejection;
        }

        $outputPath = $this->resolveOutputPath($input);
        if ($outputPath !== null) {
            return $this->writeOutput($outputPath, $content, $output);
        }

        $output->write($content);

        return Command::SUCCESS;
    }

    private function resolveFormat(InputInterface $input): string
    {
        return strtolower(is_string($input->getOption('format')) ? $input->getOption('format') : 'markdown');
    }

    private function resolveWorkflow(InputInterface $input): ?string
    {
        return is_string($input->getOption('workflow')) ? $input->getOption('workflow') : null;
    }

    private function resolveOutputPath(InputInterface $input): ?string
    {
        $outputPathRaw = $input->getOption('output');

        return is_string($outputPathRaw) ? $outputPathRaw : null;
    }

    /**
     * Select rendered content by format; returns null for an unknown format.
     */
    private function resolveContent(ArazzoDocument $document, string $format, InputInterface $input): ?string
    {
        $renderer = new Renderer();

        return match ($format) {
            'markdown', 'md' => $renderer->toMarkdown($document),
            'mermaid', 'mmd' => $renderer->toMermaid(
                $document,
                ($w = $input->getOption('workflow')) === null || !is_string($w) ? null : $w,
            ),
            default => null,
        };
    }

    /**
     * Fail fast when a supplied --workflow does not match any workflowId in the document.
     *
     * @return int|null Returns Command::FAILURE when the workflow is unknown, otherwise null.
     */
    private function rejectUnknownWorkflow(ArazzoDocument $document, ?string $workflow, OutputInterface $output): ?int
    {
        if ($workflow === null || $workflow === '' || $document->findWorkflow($workflow) !== null) {
            return null;
        }

        $output->writeln(
            '<error>Workflow "'.$workflow.'" not found. Available workflows: '.implode(', ', $document->workflows->allIds()).'.</error>',
        );

        return Command::FAILURE;
    }

    /**
     * Write rendered content to --output, surfacing write failures as a clean error instead of
     * an unhandled PHP warning or a silent success.
     *
     * @return int Command::SUCCESS or Command::FAILURE
     */
    private function writeOutput(string $outputPath, string $content, OutputInterface $output): int
    {
        if ($outputPath === '') {
            $output->writeln('<error>Output path must not be empty.</error>');

            return Command::FAILURE;
        }

        if (is_dir($outputPath)) {
            $output->writeln('<error>Output path is a directory: '.$outputPath.'</error>');

            return Command::FAILURE;
        }

        if (@file_put_contents($outputPath, $content) === false) {
            $output->writeln('<error>Failed to write output to: '.$outputPath.'</error>');

            return Command::FAILURE;
        }

        $output->writeln('<info>written</info> '.$outputPath);

        return Command::SUCCESS;
    }
}
