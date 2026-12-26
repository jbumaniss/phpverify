<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Output;

/**
 * Receives the text of a report.
 */
interface ReportOutputInterface
{
    /**
     * Writes to the standard output.
     *
     * @param string $text Text, written as it is.
     */
    public function write(string $text): void;

    /**
     * Writes to the error output.
     *
     * @param string $text Text, written as it is.
     */
    public function writeError(string $text): void;
}
