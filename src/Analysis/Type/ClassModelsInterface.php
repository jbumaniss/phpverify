<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PhpParser\Node\Name;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * The classes of the analysed source whose objects can be modelled.
 */
interface ClassModelsInterface
{
    /**
     * Returns the model of a class.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return ClassModelData Class model.
     * @throws UnsupportedException When the source declares no such class or its objects cannot be modelled.
     */
    public function model(string $key): ClassModelData;

    /**
     * Returns the type of references to objects of a named class.
     *
     * @param Name $name Name-resolved class name.
     * @return ObjectType Object type.
     * @throws UnsupportedException When the class is not a final class declared once in the source, or its declaration uses unsupported features.
     */
    public function objectType(Name $name): ObjectType;
}
