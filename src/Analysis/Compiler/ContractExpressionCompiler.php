<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PHPVerify\Analysis\Compiler\Rule\NextKeyRule;
use PHPVerify\Analysis\Compiler\Rule\OldRule;
use PHPVerify\Analysis\Compiler\Rule\PositionRule;
use PHPVerify\Analysis\Data\PropertyModelData;

/**
 * Compiler for contracts and loop annotations: the expression rules plus the reserved contract functions `\PHPVerify\position()`, `\PHPVerify\nextKey()` and `\PHPVerify\old()`.
 *
 * Contracts are specifications rather than executed code, so they may read properties of any visibility.
 */
class ContractExpressionCompiler extends ExpressionCompiler
{
    /**
     * Prepends the reserved contract functions to the expression rules.
     *
     * @inheritDoc
     */
    protected function defaultRules(): array
    {
        return [new PositionRule(), new NextKeyRule(), new OldRule(), ...parent::defaultRules()];
    }

    /**
     * Allows contracts to read properties of any visibility.
     *
     * @inheritDoc
     */
    public function allowsAccess(PropertyModelData $property): bool
    {
        return true;
    }
}
