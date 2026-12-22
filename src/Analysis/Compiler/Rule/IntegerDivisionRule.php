<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles PHP integer division: exact `/`, truncated `%` and the global `intdiv()` function.
 *
 * Division by zero, an inexact `/` (a float in PHP) and an unrepresentable quotient are unsafe.
 */
class IntegerDivisionRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * @param FunctionCallPolicy $functions Policy deciding which calls certainly invoke the global intdiv().
     */
    public function __construct(private readonly FunctionCallPolicy $functions = new FunctionCallPolicy()) {}

    /**
     * Accepts `/`, `%` and calls resolved to the global intdiv() with two positional arguments.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for integer division nodes.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Div || $node instanceof BinaryOp\Mod || $this->isIntdiv($node);
    }

    /**
     * Lists the dividend and the divisor, dividend first.
     *
     * @param Expr $node Division node accepted by supports().
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return $this->operands($node);
    }

    /**
     * Compiles both integer operands and builds the truncated quotient or remainder with its safety condition.
     *
     * @param Expr $node Division node accepted by supports().
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands and integer semantics.
     * @return ExpressionData Integer result.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        [$dividendNode, $divisorNode] = $this->operands($node);
        $dividend = $compiler->compile($dividendNode, $variables)->requireSort(SortEnum::Int);
        $divisor = $compiler->compile($divisorNode, $variables)->requireSort(SortEnum::Int);
        $quotient = self::quotient($dividend->term, $divisor->term);
        $remainder = self::remainder($dividend->term, $divisor->term, $quotient);
        $defined = SmtBuilder::not(SmtBuilder::apply('=', $divisor->term, '0'));
        $safe = SmtBuilder::and($dividend->safe, $divisor->safe, $defined);

        return match (true) {
            $node instanceof BinaryOp\Mod => $compiler->integers()->arithmetic($remainder, $safe),
            $node instanceof BinaryOp\Div => $compiler->integers()->arithmetic($quotient, SmtBuilder::and($safe, SmtBuilder::apply('=', $remainder, '0'))),
            default => $compiler->integers()->arithmetic($quotient, $safe),
        };
    }

    /**
     * Builds the quotient rounded toward zero from SMT-LIB's Euclidean division.
     *
     * @param string $dividend Integer SMT term.
     * @param string $divisor Integer SMT term.
     * @return string Integer SMT term.
     */
    private static function quotient(string $dividend, string $divisor): string
    {
        return SmtBuilder::apply(
            'ite',
            SmtBuilder::apply('>=', $dividend, '0'),
            SmtBuilder::apply('div', $dividend, $divisor),
            SmtBuilder::apply('-', SmtBuilder::apply('div', SmtBuilder::apply('-', $dividend), $divisor)),
        );
    }

    /**
     * Builds the remainder with the sign of the dividend.
     *
     * @param string $dividend Integer SMT term.
     * @param string $divisor Integer SMT term.
     * @param string $quotient Truncated quotient term.
     * @return string Integer SMT term.
     */
    private static function remainder(string $dividend, string $divisor, string $quotient): string
    {
        return SmtBuilder::apply('-', $dividend, SmtBuilder::apply('*', $divisor, $quotient));
    }

    /**
     * Returns the dividend and divisor expressions.
     *
     * @param Expr $node Division node accepted by supports().
     * @return list<Expr> Dividend and divisor.
     * @throws UnsupportedException When called with a node supports() rejects.
     */
    private function operands(Expr $node): array
    {
        return match (true) {
            $node instanceof BinaryOp => [$node->left, $node->right],
            $node instanceof Expr\FuncCall && $this->isIntdiv($node) => [$node->args[0]->value, $node->args[1]->value],
            default => throw new UnsupportedException('Unsupported expression: ' . $node->getType()),
        };
    }

    /**
     * Tells whether a node certainly calls the global intdiv() with two arguments.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for intdiv() with exactly two plain positional arguments.
     */
    private function isIntdiv(Expr $node): bool
    {
        return $node instanceof Expr\FuncCall
            && $this->functions->globalFunction($node) === 'intdiv'
            && count($node->args) === 2;
    }
}
