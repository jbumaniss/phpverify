<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\EnumScope;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Analysis\Type\EnumType;

/**
 * Compiles the static methods PHP gives every enum, `cases()`, and every backed enum, `tryFrom()`, as pure expressions.
 *
 * `from()` may throw, so it is a call resolved like calls of declared methods. A unit enum may declare its own
 * `tryFrom()`, which this rule leaves alone.
 */
class EnumStaticCallRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * @param EnumScope $enums Enums of the current analysis.
     * @param FunctionCallPolicy $functions Policy deciding whether arguments bind by position.
     */
    public function __construct(private readonly EnumScope $enums, private readonly FunctionCallPolicy $functions = new FunctionCallPolicy()) {}

    /**
     * Accepts `cases()` of an enum and `tryFrom()` of a backed enum of the source.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for calls with the exact number of plain arguments.
     */
    public function supports(Expr $node): bool
    {
        $arity = $node instanceof Expr\StaticCall && $node->name instanceof Identifier ? ['cases' => 0, 'tryfrom' => 1][$node->name->toLowerString()] ?? null : null;
        $enum = $arity === null ? null : $this->enum($node);

        return $enum !== null && ($arity === 0 || $enum->model->backing !== null)
            && $this->functions->bindsByPosition($node) && count($node->getArgs()) === $arity;
    }

    /**
     * Lists the arguments.
     *
     * @param Expr $node Static call node.
     * @return list<Expr> Arguments in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return CallResultRule::arguments($node);
    }

    /**
     * Builds the list of cases, or the case with the argument as backing value.
     *
     * @param Expr $node Static call node.
     * @param array<string, ExpressionData> $variables Variable scope of the argument.
     * @param ExpressionCompiler $compiler Compiler of the argument.
     * @return ExpressionData List of cases, or a nullable case.
     * @throws UnsupportedException When the argument does not have the type of the backing values.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $enum = $this->enum($node) ?? throw new UnsupportedException('Unsupported expression: ' . $node->getType());
        $arguments = $compiler->compileOperands(CallResultRule::arguments($node), $variables);

        return $arguments === [] ? $enum->cases() : $enum->caseOf($arguments[0]);
    }

    /**
     * Returns the enum whose static method a node calls.
     *
     * @param Expr $node PHP expression node.
     * @return EnumType|null Enum, or null for other nodes.
     */
    private function enum(Expr $node): ?EnumType
    {
        return $node instanceof Expr\StaticCall && $node->class instanceof Name ? $this->enums->named($node->class) : null;
    }
}
