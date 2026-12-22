<?php

declare(strict_types=1);

namespace PHPVerify\Analysis;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar\Int_;

final class ExpressionCompiler
{
    /**
     * @param array<string, Expression> $variables
     */
    public function compile(Expr $node, array $variables, bool $contract = false): Expression
    {
        if ($node instanceof Int_) {
            $term = (string) $node->value;
            if ($node->value < 0) {
                $term = '(- ' . substr($term, 1) . ')';
            }

            return new Expression('Int', $term);
        }

        if ($node instanceof Expr\Variable && is_string($node->name)) {
            return $variables[$node->name] ?? throw new Unsupported("Unknown variable: {$node->name}.");
        }

        if ($node instanceof Expr\ConstFetch) {
            $name = strtolower($node->name->toString());
            if (in_array($name, ['true', 'false'], true)) {
                return new Expression('Bool', $name);
            }
        }

        if ($node instanceof Expr\UnaryMinus) {
            $operand = $this->compile($node->expr, $variables, $contract)->requireSort('Int');
            $term = "(- {$operand->term})";

            return $this->arithmetic($term, $operand->safe, $contract);
        }

        if ($node instanceof Expr\BooleanNot) {
            $operand = $this->compile($node->expr, $variables, $contract)->requireSort('Bool');

            return new Expression('Bool', Logic::not($operand->term), $operand->safe);
        }

        if (!$node instanceof BinaryOp) {
            throw new Unsupported('Unsupported expression: ' . $node->getType());
        }

        $left = $this->compile($node->left, $variables, $contract);
        $right = $this->compile($node->right, $variables, $contract);
        $safe = Logic::and($left->safe, $right->safe);

        if ($node instanceof BinaryOp\BooleanAnd || $node instanceof BinaryOp\BooleanOr) {
            $left->requireSort('Bool');
            $right->requireSort('Bool');
            $and = $node instanceof BinaryOp\BooleanAnd;
            $operator = $and ? 'and' : 'or';
            $guard = $and ? $left->term : Logic::not($left->term);

            return new Expression(
                'Bool',
                "($operator {$left->term} {$right->term})",
                Logic::and($left->safe, "(=> $guard {$right->safe})"),
            );
        }

        if ($node instanceof BinaryOp\Identical || $node instanceof BinaryOp\NotIdentical) {
            $right->requireSort($left->sort);
            $term = "(= {$left->term} {$right->term})";

            return new Expression('Bool', $node instanceof BinaryOp\NotIdentical ? Logic::not($term) : $term, $safe);
        }

        $operator = match (true) {
            $node instanceof BinaryOp\Plus => '+',
            $node instanceof BinaryOp\Minus => '-',
            $node instanceof BinaryOp\Mul => '*',
            $node instanceof BinaryOp\Smaller => '<',
            $node instanceof BinaryOp\SmallerOrEqual => '<=',
            $node instanceof BinaryOp\Greater => '>',
            $node instanceof BinaryOp\GreaterOrEqual => '>=',
            default => throw new Unsupported('Unsupported binary operator: ' . $node->getType()),
        };

        $left->requireSort('Int');
        $right->requireSort('Int');
        $term = "($operator {$left->term} {$right->term})";

        return in_array($operator, ['+', '-', '*'], true)
            ? $this->arithmetic($term, $safe, $contract)
            : new Expression('Bool', $term, $safe);
    }

    private function arithmetic(string $term, string $safe, bool $contract): Expression
    {
        return new Expression(
            'Int',
            $term,
            $contract ? $safe : Logic::and($safe, Logic::integerRange($term)),
        );
    }
}
