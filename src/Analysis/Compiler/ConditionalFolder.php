<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\OutcomeData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\CommonType;

/**
 * Compiles the decision of a conditional expression without effects into one term selecting among its outcomes.
 *
 * Each outcome needs to be safe only where it is evaluated.
 */
final class ConditionalFolder
{
    /**
     * Compiles one step or outcome and everything below it.
     *
     * @param DecisionData|OutcomeData $branch Step or outcome.
     * @param array<string, ExpressionData> $variables Variable scope, holding the operands evaluated before.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData|null Value, or null when a type shows that the branch is never taken.
     * @throws UnsupportedException When an operand is unsupported or the outcomes have no common type.
     */
    public static function fold(DecisionData|OutcomeData $branch, array $variables, ExpressionCompiler $compiler): ?ExpressionData
    {
        return self::branch($branch, $variables, $compiler);
    }

    /**
     * Compiles one step or outcome, sharing one scope among all steps, since a copy for each would grow quadratically.
     *
     * @param DecisionData|OutcomeData $branch Step or outcome.
     * @param array<string, ExpressionData> $variables Variable scope, unchanged on return.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData|null Value, or null when a type shows that the branch is never taken.
     * @throws UnsupportedException When an operand is unsupported or the outcomes have no common type.
     */
    private static function branch(DecisionData|OutcomeData $branch, array &$variables, ExpressionCompiler $compiler): ?ExpressionData
    {
        return $branch instanceof OutcomeData
            ? $branch->result($compiler->compile($branch->expression, $variables))
            : self::decide($branch, $variables, $compiler);
    }

    /**
     * Compiles a step: its operands once, then the branches its test may choose.
     *
     * @param DecisionData $decision Step.
     * @param array<string, ExpressionData> $variables Variable scope, holding the operands only while the step is compiled.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData|null Value, or null when no branch is ever taken.
     * @throws UnsupportedException When an operand is unsupported or the branches have no common type.
     */
    private static function decide(DecisionData $decision, array &$variables, ExpressionCompiler $compiler): ?ExpressionData
    {
        $safe = SmtBuilder::true();
        $held = [];
        foreach ($decision->evaluated as $operand) {
            $value = $compiler->compile($operand, $variables);
            $safe = SmtBuilder::and($safe, $value->safe);
            $name = ExpressionCompiler::evaluatedName($operand);
            if (!isset($variables[$name])) {
                $variables[$name] = $value->withoutSafety();
                $held[] = $name;
            }
        }

        $test = $compiler->compile($decision->test, $variables);
        $safe = SmtBuilder::and($safe, $test->safe);
        $truth = $test->truth();
        $whenTrue = $truth === SmtBuilder::false() ? null : self::branch($decision->whenTrue, $variables, $compiler);
        $whenFalse = $truth === SmtBuilder::true() ? null : self::branch($decision->whenFalse, $variables, $compiler);
        foreach ($held as $name) {
            unset($variables[$name]);
        }

        $value = $whenTrue === null || $whenFalse === null
            ? $whenTrue ?? $whenFalse
            : self::select($truth, $whenTrue, $whenFalse, $compiler);

        return $value?->withSafety($safe);
    }

    /**
     * Selects between the values of two branches in the type accepting both.
     *
     * @param string $condition Boolean SMT term.
     * @param ExpressionData $whenTrue Value where it holds.
     * @param ExpressionData $whenFalse Value elsewhere.
     * @param ExpressionCompiler $compiler Compiler enforcing the size limit.
     * @return ExpressionData Selected value.
     * @throws UnsupportedException When no type accepts both or the result exceeds the size limit.
     */
    private static function select(string $condition, ExpressionData $whenTrue, ExpressionData $whenFalse, ExpressionCompiler $compiler): ExpressionData
    {
        $type = CommonType::of([$whenTrue, $whenFalse])
            ?? throw new UnsupportedException("Unsupported conditional expression: {$whenTrue->sort->name()} and {$whenFalse->sort->name()} have no common type.");
        $true = $type->accept($whenTrue->withoutSafety())->term;
        $false = $type->accept($whenFalse->withoutSafety())->term;

        return $compiler->bounded(new ExpressionData(
            $type,
            SmtBuilder::select($condition, $true, $false),
            SmtBuilder::and(SmtBuilder::implies($condition, $whenTrue->safe), SmtBuilder::implies(SmtBuilder::not($condition), $whenFalse->safe)),
        ));
    }
}
