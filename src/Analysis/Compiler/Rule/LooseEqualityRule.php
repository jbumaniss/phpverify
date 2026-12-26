<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * Compiles == and != for the operand types whose comparison PHP defines without converting numbers and strings.
 *
 * Integers compare by value; a comparison with a Boolean, and one of null with an integer, null, array or object, by truth;
 * null equals only the empty string among strings. An enum case equals only itself. Two strings compare numerically when both are numeric, so they
 * are supported only when one is a literal that is not numeric, which makes the comparison identity. Everything
 * else, such as integers with strings, arrays or objects with each other, gives unknown.
 */
class LooseEqualityRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts equality and inequality nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for == and !=.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Equal || $node instanceof BinaryOp\NotEqual;
    }

    /**
     * Lists both operands, left first.
     *
     * @param Expr $node Equality node.
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left, $node->right];
    }

    /**
     * Compares the operands, negating for !=.
     *
     * @param Expr $node Equality node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Boolean result.
     * @throws UnsupportedException When PHP's comparison of the operand types is not supported.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        [$left, $right] = $compiler->compileOperands([$node->left, $node->right], $variables);
        $equal = $this->equal($left, $right, $this->isNonNumeric($node->left) || $this->isNonNumeric($node->right));

        return new ExpressionData(
            SortEnum::Bool,
            $node instanceof BinaryOp\NotEqual ? SmtBuilder::not($equal) : $equal,
            SmtBuilder::and($left->safe, $right->safe),
        );
    }

    /**
     * Builds the condition under which PHP considers two values equal.
     *
     * @param ExpressionData $left Left value.
     * @param ExpressionData $right Right value.
     * @param bool $nonNumeric Whether one operand is a string known not to be numeric.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When PHP's comparison of the types is not supported.
     */
    protected function equal(ExpressionData $left, ExpressionData $right, bool $nonNumeric): string
    {
        $string = new ByteStringType();

        return match (true) {
            $left->sort instanceof NullableType => $this->nullable($left->sort, $left, $right, $nonNumeric),
            $right->sort instanceof NullableType => $this->nullable($right->sort, $right, $left, $nonNumeric),
            $left->sort instanceof EnumType, $right->sort instanceof EnumType => $this->equalCase($left, $right),
            $left->sort->equals(SortEnum::Bool), $right->sort->equals(SortEnum::Bool) => SmtBuilder::apply('=', $left->truth(), $right->truth()),
            $left->sort instanceof NullType && $right->sort->equals($string) => $string->identical($right->term, SmtBuilder::string('')),
            $right->sort instanceof NullType && $left->sort->equals($string) => $string->identical($left->term, SmtBuilder::string('')),
            $left->sort instanceof NullType && $this->equalsNullByTruth($right->sort) => $right->sort->falsy($right->term),
            $right->sort instanceof NullType && $this->equalsNullByTruth($left->sort) => $left->sort->falsy($left->term),
            $left->sort->equals(SortEnum::Int) && $right->sort->equals(SortEnum::Int),
            $nonNumeric && $left->sort->equals($string) && $right->sort->equals($string) => $left->sort->identical($left->term, $right->term),
            default => throw new UnsupportedException("Unsupported loose comparison of {$left->sort->name()} and {$right->sort->name()}."),
        };
    }

    /**
     * Compares an enum case with another value, which it equals only if both are the same case.
     *
     * PHP compiles a comparison with the literal `true` or `false` as a truth test, but gives false when the same
     * Boolean comes from a variable, so comparisons with Booleans are not supported.
     *
     * @param ExpressionData $left Left value.
     * @param ExpressionData $right Right value, one of the two being a case.
     * @return string Boolean SMT term.
     * @throws UnsupportedException For comparisons with Booleans.
     */
    private function equalCase(ExpressionData $left, ExpressionData $right): string
    {
        return match (true) {
            $left->sort->equals(SortEnum::Bool), $right->sort->equals(SortEnum::Bool) => throw new UnsupportedException("Unsupported loose comparison of {$left->sort->name()} and {$right->sort->name()}."),
            $left->sort->equals($right->sort) => $left->sort->identical($left->term, $right->term),
            default => SmtBuilder::false(),
        };
    }

    /**
     * Tells whether null equals exactly the falsy values of a type; the string "0" is falsy but not equal to null.
     *
     * @param TypeInterface $type Type compared with null.
     * @return bool True for types that cannot hold strings.
     */
    protected function equalsNullByTruth(TypeInterface $type): bool
    {
        return $type->equals(SortEnum::Int) || $type instanceof NullType || $type instanceof ArrayType || $type instanceof ObjectType;
    }

    /**
     * Compares a value that may be null, distinguishing the two cases; the comparison is symmetric.
     *
     * @param NullableType $type Type of the value.
     * @param ExpressionData $value Value that may be null.
     * @param ExpressionData $other Value it is compared with.
     * @param bool $nonNumeric Whether one operand is a string known not to be numeric.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When either case is not supported.
     */
    private function nullable(NullableType $type, ExpressionData $value, ExpressionData $other, bool $nonNumeric): string
    {
        return SmtBuilder::select(
            $type->nullness($value->term),
            $this->equal(NullType::value(), $other, $nonNumeric),
            $this->equal($type->withoutNull($value), $other, $nonNumeric),
        );
    }

    /**
     * Tells whether an operand is a string PHP never compares as a number.
     *
     * @param Expr $operand Operand.
     * @return bool True for string literals that are not numeric.
     */
    protected function isNonNumeric(Expr $operand): bool
    {
        return $operand instanceof Scalar\String_ && !is_numeric($operand->value);
    }
}
