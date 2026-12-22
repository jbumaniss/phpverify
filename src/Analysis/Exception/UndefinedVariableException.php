<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Exception;

/**
 * Raised when an expression reads a local variable that has no value on the current path.
 */
final class UndefinedVariableException extends UnsupportedException {}
