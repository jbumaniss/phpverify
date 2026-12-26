<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PhpParser\Node\Name;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Class relations of the exceptions an analysis supports, all of whose ancestors are known.
 */
interface ThrowableClassesInterface
{
    /**
     * Returns the key of a class or interface that `catch` and Throws may name.
     *
     * @param Name $name Resolved class name.
     * @return string Lower-case fully qualified name.
     * @throws UnsupportedException When what the name matches is not established.
     */
    public function matchable(Name $name): string;

    /**
     * Tells whether a class is another class or inherits from it.
     *
     * @param string $class Lower-case fully qualified name of a supported throwable class.
     * @param string $ancestor Lower-case fully qualified name of a supported throwable class or `throwable`.
     * @return bool True when every object of the class is an object of the ancestor.
     */
    public function isSubclass(string $class, string $ancestor): bool;

    /**
     * Tells whether a class certainly has no subclasses.
     *
     * @param string $class Lower-case fully qualified name of a supported throwable class.
     * @return bool True for final classes.
     */
    public function isFinal(string $class): bool;
}
