<?php

declare(strict_types=1);

namespace PHPVerify\Bridge\Console;

use PHPVerify\Runner\Output\ReportOutputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes reports to a Symfony Console output without interpreting style tags in them.
 */
final readonly class ConsoleReportOutput implements ReportOutputInterface
{
    /**
     * @param OutputInterface $output Console output; problems go to its error output when it has one.
     */
    public function __construct(private OutputInterface $output) {}

    /** @inheritDoc */
    public function write(string $text): void
    {
        $this->output->write($text, options: OutputInterface::OUTPUT_RAW);
    }

    /** @inheritDoc */
    public function writeError(string $text): void
    {
        $errors = $this->output instanceof ConsoleOutputInterface ? $this->output->getErrorOutput() : $this->output;
        $errors->write($text, options: OutputInterface::OUTPUT_RAW);
    }
}
