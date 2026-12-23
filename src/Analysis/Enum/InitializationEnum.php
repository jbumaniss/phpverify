<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * What a symbolic state establishes about whether a PHP variable exists.
 */
enum InitializationEnum
{
    case Initialized;
    case Uninitialized;
    case Potential;

    /**
     * Returns the human-readable state used in messages.
     *
     * @return string State description.
     */
    public function description(): string
    {
        return match ($this) {
            self::Initialized => 'definitely initialized',
            self::Uninitialized => 'definitely uninitialized',
            self::Potential => 'potentially initialized',
        };
    }
}
