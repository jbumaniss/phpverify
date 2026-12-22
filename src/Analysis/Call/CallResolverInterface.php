<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Call;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Resolves the calls of one function body to the contracts the analysis may rely on.
 */
interface CallResolverInterface
{
    /**
     * Instantiates the callee's contract for one call evaluation.
     *
     * @param Expr $call Function or static method call whose arguments have been evaluated.
     * @param list<ExpressionData> $arguments Argument values in order, already safe on the current path.
     * @return CallInstanceData Precondition to establish, result value and what may be assumed about it.
     * @throws UnsupportedException When the callee is unknown, unverified, recursive or called in an unsupported way.
     */
    public function instantiate(Expr $call, array $arguments): CallInstanceData;
}
