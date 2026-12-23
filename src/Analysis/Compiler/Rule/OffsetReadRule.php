<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\OffsetReadableInterface;

/**
 * Compiles `$value[$offset]` reads by delegating to the container's type; a read is safe only where the offset exists.
 */
class OffsetReadRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts offset reads with an offset; `$value[]` only appears as an assignment target.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for offset reads.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\ArrayDimFetch && $node->dim !== null;
    }

    /**
     * Lists the container and then the offset, as PHP evaluates them.
     *
     * @param Expr $node Offset read node.
     * @return list<Expr> Container and offset.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->var, $node->dim];
    }

    /**
     * Reads the offset through the container type's semantics.
     *
     * @param Expr $node Offset read node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Element value.
     * @throws UnsupportedException When the container's type has no offset semantics.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        [$container, $offset] = $compiler->compileOperands([$node->var, $node->dim], $variables);
        $type = $container->sort;

        return $type instanceof OffsetReadableInterface
            ? $type->offsetValue($container, $offset)->withSafety($type->offsetExists($container, $offset))
            : throw new UnsupportedException("Unsupported offset read of {$type->name()}.");
    }
}
