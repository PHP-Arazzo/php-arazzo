<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console;

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Loads an Arazzo document for CLI commands and formats domain/loader errors cleanly.
 *
 * @internal
 */
final readonly class DocumentLoader
{
    public static function load(?ArazzoFactory $arazzo, string $file, OutputInterface $output): ?ArazzoDocument
    {
        try {
            return ($arazzo ?? Arazzo::create())->document()->load($file);
        } catch (ArazzoException $exception) {
            $output->writeln('<error>PARSE ERROR</error> '.$exception->getMessage());

            return null;
        }
    }
}
