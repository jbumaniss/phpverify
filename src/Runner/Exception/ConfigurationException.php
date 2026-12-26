<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Exception;

/**
 * Raised when a run cannot start because its options or configuration file are invalid.
 */
final class ConfigurationException extends \RuntimeException {}
