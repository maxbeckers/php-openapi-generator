<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Command;

use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

final class DiagnosticPrinter
{
    public function writeDiagnostics(DiagnosticBag $diagnostics, OutputInterface $output): void
    {
        foreach ($diagnostics->all() as $diagnostic) {
            $output->writeln(OutputFormatter::escape((string) $diagnostic));
        }
    }

    /** @param list<string> $differences */
    public function writeDifferences(array $differences, OutputInterface $output): void
    {
        foreach ($differences as $difference) {
            $output->writeln(OutputFormatter::escape($difference));
        }
    }
}
