<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\Builtin\BuiltinFunctionRegistry;
use PHPVerify\Analysis\Compiler\Rule\ArithmeticRule;
use PHPVerify\Analysis\Compiler\Rule\ArrayLiteralRule;
use PHPVerify\Analysis\Compiler\Rule\BooleanConstantRule;
use PHPVerify\Analysis\Compiler\Rule\BooleanNotRule;
use PHPVerify\Analysis\Compiler\Rule\BuiltinFunctionRule;
use PHPVerify\Analysis\Compiler\Rule\CallResultRule;
use PHPVerify\Analysis\Compiler\Rule\CoalesceRule;
use PHPVerify\Analysis\Compiler\Rule\ComparisonRule;
use PHPVerify\Analysis\Compiler\Rule\ConcatRule;
use PHPVerify\Analysis\Compiler\Rule\EmptyRule;
use PHPVerify\Analysis\Compiler\Rule\EnumCaseRule;
use PHPVerify\Analysis\Compiler\Rule\EnumStaticCallRule;
use PHPVerify\Analysis\Compiler\Rule\IntegerDivisionRule;
use PHPVerify\Analysis\Compiler\Rule\IntegerLiteralRule;
use PHPVerify\Analysis\Compiler\Rule\IssetRule;
use PHPVerify\Analysis\Compiler\Rule\LooseEqualityRule;
use PHPVerify\Analysis\Compiler\Rule\MatchRule;
use PHPVerify\Analysis\Compiler\Rule\NullConstantRule;
use PHPVerify\Analysis\Compiler\Rule\OffsetReadRule;
use PHPVerify\Analysis\Compiler\Rule\PropertyFetchRule;
use PHPVerify\Analysis\Compiler\Rule\ShortCircuitRule;
use PHPVerify\Analysis\Compiler\Rule\StrictEqualityRule;
use PHPVerify\Analysis\Compiler\Rule\StringLiteralRule;
use PHPVerify\Analysis\Compiler\Rule\SwitchDispatchRule;
use PHPVerify\Analysis\Compiler\Rule\TernaryRule;
use PHPVerify\Analysis\Compiler\Rule\UnaryMinusRule;
use PHPVerify\Analysis\Compiler\Rule\UpdateValueRule;
use PHPVerify\Analysis\Compiler\Rule\VariableReadRule;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Data\UpdateScanData;
use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Heap\HeapScope;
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

    private ?SymbolicStateData $scope = null;

    /**
     * @param IntegerSemanticsInterface $integers ArithmeticRule safety semantics.
     * @param VariablePolicy $variables Policy deciding which variable names are locals.
     * @param list<ExpressionRuleInterface>|null $rules Rules in priority order; null uses defaultRules().
     * @param AnalysisLimitsPolicy $limits Analysis limits; the single authority for expression size and exploration steps.
     * @param FunctionCallPolicy $functions Policy deciding which function or static method a call certainly invokes.
     * @param BuiltinFunctionRegistry $builtins Supported built-in global functions.
     * @param HeapScope $heaps Heap services of the current analysis; share it with the contract compiler.
     * @param EnumScope $enums Enums the current analysis may name; share it with the contract compiler.
     */
    public function __construct(
        private readonly IntegerSemanticsInterface $integers = new BoundedIntegerSemantics(),
        private readonly VariablePolicy $variables = new VariablePolicy(),
        ?array $rules = null,
        private readonly AnalysisLimitsPolicy $limits = new AnalysisLimitsPolicy(),
        private readonly FunctionCallPolicy $functions = new FunctionCallPolicy(),
        private readonly BuiltinFunctionRegistry $builtins = new BuiltinFunctionRegistry(),
        private readonly HeapScope $heaps = new HeapScope(),
        private readonly EnumScope $enums = new EnumScope(),
    ) {
        $this->rules = $rules ?? $this->defaultRules();
    }

    /**
     * Compiles a whole expression that must not change variables: the entry point for contracts and side-effect-free evaluation.
     *
     * Every node is checked once, within maxExpressionNodes(), before compilation, so an update or a call that
     * needs a call resolver is rejected even inside an operand a rule does not compile.
     *
     * @param Expr $node PHP expression node.
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     * @return ExpressionData Compiled expression.
     * @throws UnsupportedException When the expression contains an update or such a call, or exceeds a limit or the supported subset.
     */
    public function compileSideEffectFree(Expr $node, array $variables): ExpressionData
    {
        $updates = $this->scan($node)->updates;
        $throws = array_filter($updates, static fn (array $update): bool => $update[0] instanceof Expr\Throw_);

        return match (true) {
            $updates === [] => $this->compile($node, $variables),
            $throws !== [] => throw new UnsupportedException('Unsupported side-effecting expression: Expr_Throw'),
            $this->isCall($updates[0][0]) => throw new UnsupportedException('Unsupported call in an expression evaluated without side effects: ' . $updates[0][0]->getType() . $this->builtinHint($updates[0][0])),
            default => throw new UnsupportedException('Unsupported update in an expression evaluated without side effects: ' . $updates[0][0]->getType()),
        };
    }

    /**
     * Compiles an expression in the given variable scope; rules call it for every operand.
     *
     * Callers compiling a whole expression use compileSideEffectFree(), or scan() it first. An operand whose value
     * is bound under evaluatedName(), because it was evaluated before a later effect, takes that value.
     *
     * @param Expr $node PHP expression node.
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     * @return ExpressionData Compiled expression.
     * @throws UnsupportedException When no rule supports the node or the result exceeds the size limit.
     */
    public function compile(Expr $node, array $variables): ExpressionData
    {
        $expression = $variables[self::evaluatedName($node)] ?? $this->ruleFor($node)->compile($node, $variables, $this);

        return $this->bounded($expression);
    }

    /**
     * Enforces the size limit on an intermediate result, so that rules combining many operands stop before building a larger term.
     *
     * @param ExpressionData $expression Compiled expression.
     * @return ExpressionData The same expression.
     * @throws UnsupportedException When it exceeds the size limit.
     */
    public function bounded(ExpressionData $expression): ExpressionData
    {
        return $this->limits->allowsExpression($expression) ? $expression : throw self::sizeLimitExceeded();
    }

    /**
     * Names the binding of an operand's value once evaluated, so that later effects in the same expression do not
     * change it.
     *
     * @param Expr $node Operand node.
     * @return string Name that is not a valid PHP variable name.
     */
    public static function evaluatedName(Expr $node): string
    {
        return '@' . spl_object_id($node);
    }

    /**
     * Runs a compilation in the state being evaluated, so that rules can ask what it establishes about variables without a value.
     *
     * @template T
     * @param SymbolicStateData $state State whose variables the compilation reads.
     * @param \Closure(): T $compilation Compilation to run.
     * @return T Result of the compilation.
     */
    public function inScope(SymbolicStateData $state, \Closure $compilation): mixed
    {
        $outer = $this->scope;
        $this->scope = $state;
        try {
            return $this->heaps->within($state->heap, $compilation, $state->path);
        } finally {
            $this->scope = $outer;
        }
    }

    /**
     * Tells what the compilation's state establishes about a variable's existence.
     *
     * Outside inScope(), as for contracts, an unbound variable is potentially initialized: a missing binding is
     * never proof that a variable does not exist.
     *
     * @param string $name Variable name without the dollar sign.
     * @param array<string, ExpressionData> $variables Variable scope of the compilation.
     * @return InitializationEnum Initialized when bound in the scope; otherwise as the state establishes.
     */
    public function initialization(string $name, array $variables): InitializationEnum
    {
        return isset($variables[$name])
            ? InitializationEnum::Initialized
            : $this->scope?->initialization($name) ?? InitializationEnum::Potential;
    }

    /**
     * Compiles the operands of one node in order, stopping as soon as they together exceed the size limit.
     *
     * Rules whose result contains every operand, such as calls with many arguments, use it so that the limit
     * is enforced before they build a term from the operands.
     *
     * @param list<Expr> $operands Operand nodes in evaluation order.
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     * @return list<ExpressionData> Compiled operands.
     * @throws UnsupportedException When an operand is unsupported or the operands together exceed the size limit.
     */
    public function compileOperands(array $operands, array $variables): array
    {
        $compiled = [];
        foreach ($operands as $operand) {
            $compiled[] = $this->compile($operand, $variables);
            if (!$this->limits->allowsExpressions($compiled)) {
                throw self::sizeLimitExceeded();
            }
        }

        return $compiled;
    }

    /**
     * Collects the update, call, throw and decision facts of an expression in one traversal bounded by maxExpressionNodes().
     *
     * @param Expr $expression Whole expression to scan.
     * @return UpdateScanData Effect counts, variable occurrences and effects with their targets and decisions of conditional expressions.
     * @throws UnsupportedException When the node limit is exceeded or the expression contains an effect other than an update, a call or a throw.
     */
    public function scan(Expr $expression): UpdateScanData
    {
        $nodes = 0;
        $updatesBelow = $occurrences = $updates = $decisions = [];
        $this->visit($expression, $nodes, $updatesBelow, $occurrences, $updates, $decisions);

        return new UpdateScanData($updatesBelow, $occurrences, $updates, $decisions);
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
     * Returns the function call policy shared by rules and call resolution.
     *
     * @return FunctionCallPolicy Function and static method resolution policy.
     */
    public function functions(): FunctionCallPolicy
    {
        return $this->functions;
    }

    /**
     * Returns the built-in functions shared by program and contract compilation.
     *
     * @return BuiltinFunctionRegistry Supported built-in global functions.
     */
    public function builtins(): BuiltinFunctionRegistry
    {
        return $this->builtins;
    }

    /**
     * Returns the heap services shared by program and contract compilation.
     *
     * @return HeapScope Heap services of the current analysis.
     */
    public function heaps(): HeapScope
    {
        return $this->heaps;
    }

    /**
     * Returns the enums shared by program and contract compilation.
     *
     * @return EnumScope Enums of the current analysis.
     */
    public function enums(): EnumScope
    {
        return $this->enums;
    }

    /**
     * Tells whether compiled code may read a property, as PHP's visibility rules decide for the analysed class.
     *
     * @param PropertyModelData $property Read property.
     * @return bool True when the read is allowed.
     */
    public function allowsRead(PropertyModelData $property): bool
    {
        return $this->heaps->mayRead($property);
    }

    /**
     * Tells whether compiled code may write a property, as PHP's visibility rules decide for the analysed class.
     *
     * @param PropertyModelData $property Written property.
     * @return bool True when the write is allowed.
     */
    public function allowsWrite(PropertyModelData $property): bool
    {
        return $this->heaps->mayWrite($property);
    }

    /**
     * Tells whether a node is a call that its evaluation must apply through a call resolver.
     *
     * Every call form (function, method and static calls, object creation and first-class callables) is such
     * an effect unless a rule other than CallResultRule compiles it as a pure expression, as BuiltinFunctionRule
     * does for built-in functions. This holds whether or not CallResultRule is installed, so a rule that skips
     * an operand can never discard a call.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for calls that are not pure expressions of the installed rules.
     */
    public function isCall(Expr $node): bool
    {
        if (!$node instanceof Expr\CallLike) {
            return false;
        }

        $rule = $this->findRule($node);

        return $rule === null || $rule instanceof CallResultRule;
    }

    /**
     * Tells whether a node has an effect other than an update, a call or a throw, which no rule may compile or skip.
     *
     * Such a node is rejected wherever it occurs, even inside an operand a rule does not compile, so it can never be discarded.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for output, inclusion, evaluation, termination, generators, shell execution and cloning.
     */
    protected function isUnsupportedEffect(Expr $node): bool
    {
        return $node instanceof Expr\Print_
            || $node instanceof Expr\Include_
            || $node instanceof Expr\Eval_
            || $node instanceof Expr\Exit_
            || $node instanceof Expr\Yield_
            || $node instanceof Expr\YieldFrom
            || $node instanceof Expr\ShellExec
            || $node instanceof Expr\Clone_;
    }

    /**
     * Suggests the fully qualified form of a call written with the unqualified name of a built-in function.
     *
     * @param Expr $call Call rejected as needing a call resolver.
     * @return string Hint starting with a separator, or an empty string.
     */
    private function builtinHint(Expr $call): string
    {
        $name = $call instanceof Expr\FuncCall && $call->name instanceof Node\Name && !$call->name instanceof Node\Name\FullyQualified
            ? $call->name->toString()
            : null;

        return $name !== null && $this->builtins->find($name) !== null
            ? ". Write \\{$name}(...) to call the built-in function."
            : '';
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
            new StringLiteralRule(),
            new ArrayLiteralRule(),
            new BooleanConstantRule(),
            new NullConstantRule(),
            new EnumCaseRule(),
            new IssetRule($this->variables),
            new EmptyRule($this->variables),
            new CoalesceRule(),
            new VariableReadRule($this->variables),
            new UnaryMinusRule(),
            new BooleanNotRule(),
            new ShortCircuitRule(),
            new TernaryRule(),
            new MatchRule(),
            new SwitchDispatchRule(),
            new StrictEqualityRule(),
            new LooseEqualityRule(),
            new ArithmeticRule(),
            new ConcatRule(),
            new IntegerDivisionRule(),
            new BuiltinFunctionRule($this->functions, $this->builtins),
            new EnumStaticCallRule($this->enums, $this->functions),
            new OffsetReadRule(),
            new PropertyFetchRule(),
            new ComparisonRule(),
            new UpdateValueRule(),
            new CallResultRule(),
        ];
    }

    /**
     * Visits a node and its descendants, counting nodes, variable occurrences and effects (updates, calls and throws).
     *
     * A conditional expression's decision may add expressions the source does not write, such as the exception of an
     * unhandled match; they are visited like its operands.
     *
     * @param Node $node Node to visit.
     * @param int $nodes Nodes visited so far.
     * @param array<int, int> $updatesBelow Effect count per node containing effects.
     * @param array<string, int> $occurrences Occurrences per variable name.
     * @param list<array{Expr, string|null, int}> $updates Each effect, the statically named variable it updates (null for calls and throws) and that variable's occurrences in its assigned expression.
     * @param array<int, DecisionData> $decisions Decision per conditional expression.
     * @return int Number of effects in the node's subtree.
     * @throws UnsupportedException When the node limit is exceeded or the node has an unsupported effect.
     */
    private function visit(Node $node, int &$nodes, array &$updatesBelow, array &$occurrences, array &$updates, array &$decisions): int
    {
        if (++$nodes > $this->limits->maxExpressionNodes()) {
            throw new UnsupportedException('Symbolic expression node limit exceeded.');
        }

        if ($node instanceof Expr && $this->isUnsupportedEffect($node)) {
            throw new UnsupportedException('Unsupported side-effecting expression: ' . $node->getType());
        }

        if ($node instanceof Expr\Variable && is_string($node->name)) {
            $occurrences[$node->name] = ($occurrences[$node->name] ?? 0) + 1;
        }

        $target = $node instanceof Expr && UpdateValueRule::isUpdate($node) ? UpdateValueRule::targetName($node) : null;
        $before = $target === null ? 0 : $occurrences[$target] ?? 0;
        $count = 0;
        foreach (self::children($node) as $child) {
            $count += $this->visit($child, $nodes, $updatesBelow, $occurrences, $updates, $decisions);
        }

        $decision = $node instanceof Expr ? $this->decision($node) : null;
        if ($decision !== null) {
            $decisions[spl_object_id($node)] = $decision;
            foreach ($decision->added() as $expression) {
                $count += $this->visit($expression, $nodes, $updatesBelow, $occurrences, $updates, $decisions);
            }
        }

        if ($node instanceof Expr && UpdateValueRule::isUpdate($node)) {
            $updates[] = [$node, $target, $target === null ? 0 : $occurrences[$target] - $before - 1];
            ++$count;
        } elseif ($node instanceof Expr && ($node instanceof Expr\Throw_ || $this->isCall($node))) {
            $updates[] = [$node, null, 0];
            ++$count;
        }

        if ($count > 0) {
            $updatesBelow[spl_object_id($node)] = $count;
        }

        return $count;
    }

    /**
     * Lists the nodes directly below a node.
     *
     * @param Node $node Parent node.
     * @return list<Node> Children in source order.
     */
    public static function children(Node $node): array
    {
        $children = [];
        foreach ($node->getSubNodeNames() as $name) {
            $children = [...$children, ...array_values(array_filter(is_array($node->$name) ? $node->$name : [$node->$name], static fn (mixed $child): bool => $child instanceof Node))];
        }

        return $children;
    }

    /**
     * Describes how a node is evaluated when its rule evaluates some operands conditionally.
     *
     * @param Expr $node PHP expression node.
     * @return DecisionData|null Decision, or null for other nodes.
     * @throws UnsupportedException When the rule cannot describe the node.
     */
    private function decision(Expr $node): ?DecisionData
    {
        $rule = $this->findRule($node);

        return $rule instanceof ConditionalEvaluationInterface ? $rule->decision($node) : null;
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
        return $this->findRule($node) ?? throw new UnsupportedException('Unsupported expression: ' . $node->getType());
    }

    /**
     * Creates the error reported when a compiled expression exceeds the size limit.
     *
     * @return UnsupportedException Size limit error.
     */
    private static function sizeLimitExceeded(): UnsupportedException
    {
        return new UnsupportedException('Symbolic expression size limit exceeded.');
    }

    /**
     * Finds the first rule supporting the node.
     *
     * @param Expr $node PHP expression node.
     * @return ExpressionRuleInterface|null Matching rule, or null when no rule matches.
     */
    private function findRule(Expr $node): ?ExpressionRuleInterface
    {
        foreach ($this->rules as $rule) {
            if ($rule->supports($node)) {
                return $rule;
            }
        }

        return null;
    }
}
