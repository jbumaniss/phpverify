<?php

declare(strict_types=1);

namespace PHPVerify\Generation\PhpUnit;

use PHPVerify\Project\Data\VerifiedDeclarationData;

/**
 * Names the test class of a declaration: one per class, and one per function; extend to name them differently.
 */
class TestClassNamer
{
    /**
     * Names a test class relative to the namespace of the generated tests.
     *
     * The source namespace is kept below it, so declarations of the same short name do not collide.
     *
     * @param VerifiedDeclarationData $declaration Function or method under test.
     * @return string Class name with sub-namespace, such as `App\InventoryContractTest`.
     */
    public function name(VerifiedDeclarationData $declaration): string
    {
        $name = $declaration->class?->namespacedName?->toString();
        if ($name !== null) {
            return $name . 'ContractTest';
        }
        $parts = explode('\\', (string) $declaration->function->namespacedName);
        $function = self::studly((string) array_pop($parts));

        return implode('\\', [...$parts, $function . 'FunctionContractTest']);
    }

    /**
     * Converts a function or method name to the form used inside test names.
     *
     * @param string $name Name such as `reserve_stock`.
     * @return string Name such as `ReserveStock`.
     */
    public static function studly(string $name): string
    {
        return str_replace('_', '', ucwords($name, '_'));
    }
}
