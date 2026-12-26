<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PHPVerify\Analysis\Data\ClassModelData;

/**
 * Decides which classes keep every object well-formed: their guarded properties initialized and satisfying
 * their refinements whenever code outside the class can observe the object.
 *
 * A class earns trust only when every method that can write its properties is verified; objects created by
 * reflection, unserialization or closures bound to the class are outside this trust boundary.
 */
interface ClassTrustInterface
{
    /**
     * Tells whether objects of a class may be assumed well-formed.
     *
     * @param ClassModelData $class Class of the objects.
     * @return bool True when the class's writers are verified.
     */
    public function trusts(ClassModelData $class): bool;
}
