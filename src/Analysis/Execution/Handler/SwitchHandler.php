<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Compiler\Node\SwitchDispatchNode;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Execution\Completion\SwitchFrame;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Executes switch statements: evaluates which case is entered, then the cases in source order, each continuing with
 * the states that enter it and those falling through from the one before.
 */
class SwitchHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Accepts switch statements.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for switch.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Switch_;
    }

    /**
     * Executes the statement on every path of its dispatch.
     *
     * @param Stmt $statement Switch statement.
     * @param SymbolicStateData $state State before the subject.
     * @param ExecutionContextInterface $context Context for evaluation and nested statements.
     * @return list<SymbolicStateData> States leaving by a jump, after the last case or without entering any.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        assert($statement instanceof Stmt\Switch_);
        $entries = $this->entries($statement, $state, $context);
        $frame = new SwitchFrame();
        $ends = $context->completions()->within($frame, static function () use ($statement, $entries, $context): array {
            $falling = [];
            foreach ($statement->cases as $position => $case) {
                $falling = $context->walk($case->stmts, [...$falling, ...$entries[$position]]);
            }

            return [...$falling, ...$entries[count($statement->cases)]];
        });

        return [...$ends, ...$frame->exits()];
    }

    /**
     * Evaluates the subject and the case conditions PHP reaches, grouping the states by the case they enter.
     *
     * @param Stmt\Switch_ $switch Switch statement.
     * @param SymbolicStateData $state State before the subject.
     * @param ExecutionContextInterface $context Context for evaluation.
     * @return list<list<SymbolicStateData>> States entering each case, then those entering none.
     */
    private function entries(Stmt\Switch_ $switch, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $entries = array_fill(0, count($switch->cases) + 1, []);
        $dispatch = new SwitchDispatchNode($switch->cond, array_map(static fn (Stmt\Case_ $case): ?Expr => $case->cond, $switch->cases));
        foreach ($context->evaluations($dispatch, $state) as $evaluation) {
            $dispatched = $evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $evaluation->value));
            $entered = false;
            foreach (array_keys($entries) as $position) {
                $enters = self::enters($evaluation->value->term, $position);
                if ($enters !== SmtBuilder::false()) {
                    $context->size()->reserve(...($entered ? [$dispatched->path, $enters] : []));
                    $entered = true;
                    $entries[$position][] = $dispatched->assuming($enters);
                }
            }
        }

        return $entries;
    }

    /**
     * Builds the condition under which a dispatch chooses a position.
     *
     * @param string $chosen Dispatch value; a literal when one path determines it.
     * @param int $position Position of a case.
     * @return string Boolean SMT term.
     */
    private static function enters(string $chosen, int $position): string
    {
        $literal = SmtBuilder::integer($position);

        return match (true) {
            $chosen === $literal => SmtBuilder::true(),
            ctype_digit($chosen) => SmtBuilder::false(),
            default => SmtBuilder::apply('=', $chosen, $literal),
        };
    }

    /**
     * Declares the variables the subject, any condition or any case may change.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving nested statements and expressions.
     * @return list<string> Changed variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        assert($statement instanceof Stmt\Switch_);
        $parts = [$statement->cond];
        foreach ($statement->cases as $case) {
            $parts = [...$parts, ...($case->cond === null ? [] : [$case->cond]), ...$case->stmts];
        }

        return $context->modifiedBy($parts);
    }
}
