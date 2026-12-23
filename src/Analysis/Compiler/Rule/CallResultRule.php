<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Compiles a function, static or instance method call, or an object creation, to the result its evaluation already bound.
 *
 * The side-effect evaluator applies such calls through a call resolver and binds each result under
 * UpdateValueRule::resultName(); a call compiled without that binding, such as one in a contract, is
 * unsupported. Rules listed earlier, such as BuiltinFunctionRule, claim the calls they compile directly.
 */
class CallResultRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Tells whether a node calls a function or method by name, or creates an object of a named class, as opposed to creating a first-class callable.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for function, static and named instance method calls and `new` with a class name.
     */
    public static function isCall(Expr $node): bool
    {
        $named = ($node instanceof Expr\New_ && $node->class instanceof Name) || ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier);

        return ($node instanceof Expr\FuncCall || $node instanceof Expr\StaticCall || $named) && !$node->isFirstClassCallable();
    }

    /**
     * Returns the operands of a call in PHP's evaluation order: the receiver of an instance method call, then the
     * arguments in source order.
     *
     * @param Expr $call Call node.
     * @return list<Expr> Receiver and argument values; empty for other nodes.
     */
    public static function arguments(Expr $call): array
    {
        $arguments = $call instanceof Expr\CallLike && !$call->isFirstClassCallable() ? $call->getArgs() : [];
        $values = array_map(static fn (Arg $argument): Expr => $argument->value, $arguments);

        return $call instanceof Expr\MethodCall ? [$call->var, ...$values] : $values;
    }

    /**
     * Accepts function and static method calls and object creation.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for calls.
     */
    public function supports(Expr $node): bool
    {
        return self::isCall($node);
    }

    /**
     * Lists the arguments, which PHP evaluates left to right before the call.
     *
     * @param Expr $node Call node.
     * @return list<Expr> Argument expressions.
     */
    public function evaluationOrder(Expr $node): array
    {
        return self::arguments($node);
    }

    /**
     * Returns the bound result of the call.
     *
     * @param Expr $node Call node.
     * @param array<string, ExpressionData> $variables Scope holding bound call results.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Result of the call.
     * @throws UnsupportedException When the call was not evaluated with side effects.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return $variables[UpdateValueRule::resultName($node)]
            ?? throw new UnsupportedException('Unsupported call in an expression evaluated without side effects: ' . $node->getType());
    }
}
