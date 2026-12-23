<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * Visibility of a property or method.
 */
enum VisibilityEnum
{
    case Public;
    case Protected;
    case Private;

    /**
     * Returns the PHP keyword used in messages.
     *
     * @return string Keyword.
     */
    public function keyword(): string
    {
        return strtolower($this->name);
    }
}
