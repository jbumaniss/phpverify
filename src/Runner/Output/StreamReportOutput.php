<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Output;

/**
 * Writes reports to two open streams.
 */
final readonly class StreamReportOutput implements ReportOutputInterface
{
    /**
     * @param resource $output Stream receiving results.
     * @param resource $errors Stream receiving problems.
     */
    public function __construct(private mixed $output, private mixed $errors) {}

    /** @inheritDoc */
    public function write(string $text): void
    {
        fwrite($this->output, $text);
    }

    /** @inheritDoc */
    public function writeError(string $text): void
    {
        fwrite($this->errors, $text);
    }
}
