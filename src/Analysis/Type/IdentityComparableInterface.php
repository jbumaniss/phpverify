<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;

/**
 * A type whose values can be compared with `===` to values of other types that it does not accept by conversion.
 *
 * `ArrayKeyType` compares keys with ints and strings this way: converting a string to a key would have to apply
 * PHP's key conversion, which identity does not.
 */
interface IdentityComparableInterface
{
    /**
     * Builds PHP's identity of a value of this type and a value of another type.
     *
     * @param string $term SMT term of the value of this type.
     * @param ExpressionData $other Other value.
     * @return string|null Boolean SMT term, or null when the other type is not comparable this way.
     */
    public function identicalTo(string $term, ExpressionData $other): ?string;
}
