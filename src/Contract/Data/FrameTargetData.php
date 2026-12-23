<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * One declared modification target: an object, or one property of it, named through a parameter or `$this`.
 */
final readonly class FrameTargetData
{
    /**
     * @param string $variable Parameter name, or `this`, without the dollar sign.
     * @param string|null $property Property name; null covers every property of the object.
     */
    public function __construct(public string $variable, public ?string $property) {}

    /**
     * Describes the target as written.
     *
     * @return string Target such as `$this->balance`.
     */
    public function describe(): string
    {
        return '$' . $this->variable . ($this->property === null ? '' : '->' . $this->property);
    }
}
