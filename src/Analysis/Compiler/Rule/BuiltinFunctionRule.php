<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\Builtin\BuiltinFunctionInterface;
use PHPVerify\Analysis\Compiler\Builtin\BuiltinFunctionRegistry;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;

/**
 * Compiles calls that certainly invoke a supported built-in global function.
 */
class BuiltinFunctionRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * @param FunctionCallPolicy $functions Policy deciding which global function a call certainly invokes.
     * @param BuiltinFunctionRegistry $builtins Supported built-in functions.
     */
    public function __construct(
        private readonly FunctionCallPolicy $functions = new FunctionCallPolicy(),
        private readonly BuiltinFunctionRegistry $builtins = new BuiltinFunctionRegistry(),
    ) {}

    /**
     * Accepts a call of a registered global function with a supported number of plain positional arguments.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for supported built-in calls.
     */
    public function supports(Expr $node): bool
    {
        return $this->function($node) !== null;
    }

    /**
     * Lists the arguments, which PHP evaluates left to right.
     *
     * @param Expr $node Call accepted by supports().
     * @return list<Expr> Argument expressions.
     */
    public function evaluationOrder(Expr $node): array
    {
        return CallResultRule::arguments($node);
    }

    /**
     * Compiles the arguments in order and applies the function's semantics.
     *
     * @param Expr $node Call accepted by supports().
     * @param array<string, ExpressionData> $variables Variable scope for the arguments.
     * @param ExpressionCompiler $compiler Compiler for the arguments and integer semantics.
     * @return ExpressionData Call result.
     * @throws UnsupportedException When the call is not a supported built-in call.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $function = $this->function($node) ?? throw new UnsupportedException('Unsupported expression: ' . $node->getType());

        return $function->compile(
            array_map(static fn (Expr $argument): ExpressionData => $compiler->compile($argument, $variables), CallResultRule::arguments($node)),
            $compiler,
        );
    }

    /**
     * Returns the built-in function a node certainly calls.
     *
     * @param Expr $node PHP expression node.
     * @return BuiltinFunctionInterface|null Implementation, or null when the node is not a supported built-in call.
     */
    private function function(Expr $node): ?BuiltinFunctionInterface
    {
        $name = $node instanceof Expr\FuncCall ? $this->functions->globalFunction($node) : null;
        $function = $name === null ? null : $this->builtins->find($name);

        return $function !== null && $function->accepts(count(CallResultRule::arguments($node))) ? $function : null;
    }
}
