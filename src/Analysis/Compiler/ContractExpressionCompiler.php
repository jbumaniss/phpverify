<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PHPVerify\Analysis\Compiler\Rule\PositionRule;

/**
 * Compiler for contracts and loop annotations: the expression rules plus reserved contract functions such as `\PHPVerify\position()`.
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
        return [new PositionRule(), ...parent::defaultRules()];
    }
}
