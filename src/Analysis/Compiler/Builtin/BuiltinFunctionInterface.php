<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Semantics of one side-effect-free global PHP function, usable in program code and contracts.
 */
interface BuiltinFunctionInterface
{
    /**
     * Returns the global function name this implementation models.
     *
     * @return string Lower-case name without namespace.
     */
    public function name(): string;

    /**
     * Tells whether a call with the given number of positional arguments is modelled.
     *
     * @param int $arguments Number of arguments.
     * @return bool True when the arity is supported.
     */
    public function accepts(int $arguments): bool;

    /**
     * Builds the call's value from its compiled arguments, keeping every argument's safety condition.
     *
     * The arguments together fit in the size limit; bind an argument used more than once with SmtBuilder::let()
     * rather than repeating its term, so the result stays proportional to them.
     *
     * @param list<ExpressionData> $arguments Compiled arguments in evaluation order; their count is accepted and their combined size is within the limit.
     * @param ExpressionCompiler $compiler Compiler providing the integer semantics.
     * @return ExpressionData Result with the condition under which PHP returns it without error or type change.
     * @throws UnsupportedException When an argument has an unsupported sort.
     */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData;
}
