<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\Rule\ArithmeticRule;
use PHPVerify\Analysis\Compiler\Rule\BooleanConstantRule;
use PHPVerify\Analysis\Compiler\Rule\BooleanNotRule;
use PHPVerify\Analysis\Compiler\Rule\ComparisonRule;
use PHPVerify\Analysis\Compiler\Rule\IntegerDivisionRule;
use PHPVerify\Analysis\Compiler\Rule\IntegerLiteralRule;
use PHPVerify\Analysis\Compiler\Rule\ShortCircuitRule;
use PHPVerify\Analysis\Compiler\Rule\StrictEqualityRule;
use PHPVerify\Analysis\Compiler\Rule\UnaryMinusRule;
use PHPVerify\Analysis\Compiler\Rule\UpdateValueRule;
use PHPVerify\Analysis\Compiler\Rule\VariableReadRule;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Analysis\Policy\VariablePolicy;
use PHPVerify\Analysis\Semantics\BoundedIntegerSemantics;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;

/**
 * Compiles PHP expressions by dispatching each node to the first rule that supports it.
 */
class ExpressionCompiler
{
    /** @var list<ExpressionRuleInterface> */
    private readonly array $rules;

    /**
     * @param IntegerSemanticsInterface $integers ArithmeticRule safety semantics.
     * @param VariablePolicy $variables Policy deciding which variable names are locals.
     * @param list<ExpressionRuleInterface>|null $rules Rules in priority order; null uses defaultRules().
     * @param AnalysisLimitsPolicy $limits Analysis limits; the single authority for expression size and exploration steps.
     * @param FunctionCallPolicy $functions Policy deciding which global function a call certainly invokes.
     */
    public function __construct(
        private readonly IntegerSemanticsInterface $integers = new BoundedIntegerSemantics(),
        private readonly VariablePolicy $variables = new VariablePolicy(),
        ?array $rules = null,
        private readonly AnalysisLimitsPolicy $limits = new AnalysisLimitsPolicy(),
        private readonly FunctionCallPolicy $functions = new FunctionCallPolicy(),
    ) {
        $this->rules = $rules ?? $this->defaultRules();
    }

    /**
     * Compiles an expression in the given variable scope; rules call it for every operand.
     *
     * @param Expr $node PHP expression node.
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     * @return ExpressionData Compiled expression.
     * @throws UnsupportedException When no rule supports the node or the result exceeds the size limit.
     */
    public function compile(Expr $node, array $variables): ExpressionData
    {
        $expression = $this->ruleFor($node)->compile($node, $variables, $this);

        return $this->limits->allowsExpression($expression)
            ? $expression
            : throw new UnsupportedException('Symbolic expression size limit exceeded.');
    }

    /**
     * Returns the arithmetic semantics shared by all rules.
     *
     * @return IntegerSemanticsInterface ArithmeticRule safety semantics.
     */
    public function integers(): IntegerSemanticsInterface
    {
        return $this->integers;
    }

    /**
     * Returns the analysis limits shared with statement execution.
     *
     * @return AnalysisLimitsPolicy Expression-size and exploration limits.
     */
    public function limits(): AnalysisLimitsPolicy
    {
        return $this->limits;
    }

    /**
     * Returns the variable policy shared with statement execution.
     *
     * @return VariablePolicy Local variable policy.
     */
    public function variables(): VariablePolicy
    {
        return $this->variables;
    }

    /**
     * Returns the function call policy shared by rules recognising built-in functions.
     *
     * @return FunctionCallPolicy Global function resolution policy.
     */
    public function functions(): FunctionCallPolicy
    {
        return $this->functions;
    }

    /**
     * Lists the built-in rules; override to add or replace rules.
     *
     * @return list<ExpressionRuleInterface> Rules in priority order.
     */
    protected function defaultRules(): array
    {
        return [
            new IntegerLiteralRule(),
            new BooleanConstantRule(),
            new VariableReadRule($this->variables),
            new UnaryMinusRule(),
            new BooleanNotRule(),
            new ShortCircuitRule(),
            new StrictEqualityRule(),
            new ArithmeticRule(),
            new IntegerDivisionRule($this->functions),
            new ComparisonRule(),
            new UpdateValueRule(),
        ];
    }

    /**
     * Finds the first rule supporting the node, the rule that compiles it.
     *
     * @param Expr $node PHP expression node.
     * @return ExpressionRuleInterface Matching rule.
     * @throws UnsupportedException When no rule matches.
     */
    public function ruleFor(Expr $node): ExpressionRuleInterface
    {
        foreach ($this->rules as $rule) {
            if ($rule->supports($node)) {
                return $rule;
            }
        }

        throw new UnsupportedException('Unsupported expression: ' . $node->getType());
    }
}
