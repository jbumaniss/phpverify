<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Exception;

/**
 * Raised when source or a contract leaves the supported subset; always yields an unknown result.
 */
class UnsupportedException extends \RuntimeException {}
