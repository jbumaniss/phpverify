<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Call;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Call resolver that also models calls creating or changing objects, such as `new`, given the caller's state.
 *
 * Resolvers implementing only CallResolverInterface keep resolving calls that leave object state unchanged.
 */
interface ObjectCallResolverInterface extends CallResolverInterface
{
    /**
     * Instantiates the contract of a call in the caller's state.
     *
     * @param Expr $call Call node.
     * @param list<ExpressionData> $arguments Evaluated arguments in source order.
     * @param SymbolicStateData $state Caller state after evaluating the arguments, holding the heap before the call.
     * @return CallInstanceData Precondition, result, assumption and the heap after the call.
     * @throws UnsupportedException When the call cannot be resolved soundly.
     */
    public function instantiateIn(Expr $call, array $arguments, SymbolicStateData $state): CallInstanceData;
}
