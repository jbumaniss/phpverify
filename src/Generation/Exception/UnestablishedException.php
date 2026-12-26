<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Exception;

/**
 * Reports why no reliable expectation could be established; the message is the reason.
 */
final class UnestablishedException extends \RuntimeException {}
