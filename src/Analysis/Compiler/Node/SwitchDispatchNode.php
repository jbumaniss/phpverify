<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Node;

use PhpParser\Node\Expr;

/**
 * The evaluation PHP performs to choose where a switch statement starts, as an expression.
 *
 * Its value is the position of the first case equal to the subject, of the default case when none is, or the number
 * of cases when there is no default either.
 */
final class SwitchDispatchNode extends Expr
{
    /**
     * @param Expr $cond Subject of the switch.
     * @param list<Expr|null> $cases Condition of each case in source order; null for the default case.
     */
    public function __construct(public Expr $cond, public array $cases)
    {
        parent::__construct();
    }

    /**
     * @return list<string> Names of the properties holding child nodes.
     */
    public function getSubNodeNames(): array
    {
        return ['cond', 'cases'];
    }

    /**
     * @return string Node type, named after the statement for messages.
     */
    public function getType(): string
    {
        return 'Stmt_Switch';
    }
}
