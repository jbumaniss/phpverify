<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Exception;

/**
 * Reports that generation for one function reached a limit; what was generated before remains valid.
 */
final class GenerationLimitException extends \RuntimeException {}
