<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Enum\ContractKindEnum;
use PHPVerify\Contract\Data\FrameTargetData;
use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Modifies;
use PHPVerify\Requires;

/**
 * Reads contract attributes from a function and parses their expressions.
 */
class ContractReader
{
    /**
     * @param Parser $parser Parser for contract expressions.
     */
    public function __construct(private readonly Parser $parser) {}

    /**
     * Tells whether the function declares at least one contract attribute.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return bool True when a contract attribute is present.
     */
    public function hasContract(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        foreach ($this->attributes($function) as $attribute) {
            if ($this->kindOf($attribute) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collects the function's preconditions and postconditions.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return ContractsData Contract expressions in declaration order.
     * @throws UnsupportedException When an attribute is malformed or no postcondition exists.
     */
    public function read(Stmt\Function_|Stmt\ClassMethod $function): ContractsData
    {
        return $this->contracts(
            $this->expressionsOf($function, ContractKindEnum::Requires),
            $this->expressionsOf($function, ContractKindEnum::Ensures),
            array_map($this->frameTarget(...), $this->expressionsOf($function, ContractKindEnum::Modifies)),
        );
    }

    /**
     * Lists the expressions of one contract kind in declaration order.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param ContractKindEnum $kind Contract kind to collect.
     * @return list<string> Contract expressions in PHP syntax.
     * @throws UnsupportedException When a matching attribute has no single literal string.
     */
    private function expressionsOf(Stmt\Function_|Stmt\ClassMethod|Stmt\Class_ $function, ContractKindEnum $kind): array
    {
        $matching = array_filter($this->attributes($function), fn (Node\Attribute $attribute): bool => $this->kindOf($attribute) === $kind);

        return array_values(array_map($this->expressionOf(...), $matching));
    }

    /**
     * Reads and parses the invariants a class declares.
     *
     * @param Stmt\Class_ $class Class declaration.
     * @return list<Expr> Invariant expressions over `$this`.
     * @throws UnsupportedException When an invariant is not one literal expression.
     */
    public function invariants(Stmt\Class_ $class): array
    {
        return array_map($this->parse(...), $this->expressionsOf($class, ContractKindEnum::Invariant));
    }

    /**
     * Parses one contract expression.
     *
     * @param string $expression Contract expression in PHP syntax.
     * @return Expr Parsed expression node.
     * @throws UnsupportedException When the text is not exactly one expression.
     */
    public function parse(string $expression): Expr
    {
        $nodes = $this->parser->parse('<?php return ' . $expression . ';') ?? [];
        $return = count($nodes) === 1 ? $nodes[0] : null;

        return $return instanceof Stmt\Return_ && $return->expr !== null
            ? $return->expr
            : throw new UnsupportedException('Contract must contain exactly one expression.');
    }

    /**
     * Maps lowercase attribute class names to contract kinds; override to accept other attributes.
     *
     * @return array<string, ContractKindEnum> Lowercase class name mapped to kind.
     */
    protected function attributeKinds(): array
    {
        return [
            strtolower(Requires::class) => ContractKindEnum::Requires,
            strtolower(Ensures::class) => ContractKindEnum::Ensures,
            strtolower(Modifies::class) => ContractKindEnum::Modifies,
            strtolower(Invariant::class) => ContractKindEnum::Invariant,
        ];
    }

    /**
     * Lists the argument names accepted for the contract expression.
     *
     * @return list<string> Named-argument names.
     */
    protected function argumentNames(): array
    {
        return ['expression', 'target'];
    }

    /**
     * Builds the contract set, requiring at least one postcondition.
     *
     * @param list<string> $requires Precondition expressions.
     * @param list<string> $ensures Postcondition expressions.
     * @param list<FrameTargetData> $modifies Declared modification targets.
     * @return ContractsData Contract set.
     * @throws UnsupportedException When no postcondition exists.
     */
    private function contracts(array $requires, array $ensures, array $modifies): ContractsData
    {
        return $ensures === []
            ? throw new UnsupportedException('At least one postcondition is required.')
            : new ContractsData($requires, $ensures, $modifies);
    }

    /**
     * Parses a modification target: `$name` or `$name->property`.
     *
     * @param string $target Target as written in the attribute.
     * @return FrameTargetData Parsed target.
     * @throws UnsupportedException For any other form.
     */
    protected function frameTarget(string $target): FrameTargetData
    {
        return preg_match('/^\$([a-zA-Z_]\w*)(?:->([a-zA-Z_]\w*))?$/D', trim($target), $match) === 1
            ? new FrameTargetData($match[1], ($match[2] ?? '') === '' ? null : $match[2])
            : throw new UnsupportedException("Unsupported modification target {$target}: write \$name or \$name->property.");
    }

    /**
     * Lists all attributes of the function across attribute groups.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<Node\Attribute> Attributes in source order.
     */
    private function attributes(Stmt\Function_|Stmt\ClassMethod|Stmt\Class_ $function): array
    {
        return array_merge(...array_map(static fn (Node\AttributeGroup $group): array => $group->attrs, $function->attrGroups));
    }

    /**
     * Returns the contract kind of an attribute.
     *
     * @param Node\Attribute $attribute Attribute node.
     * @return ContractKindEnum|null Kind, or null for unrelated attributes.
     */
    private function kindOf(Node\Attribute $attribute): ?ContractKindEnum
    {
        return $this->attributeKinds()[strtolower($attribute->name->toString())] ?? null;
    }

    /**
     * Returns the literal expression string of a contract attribute.
     *
     * @param Node\Attribute $attribute Contract attribute.
     * @return string Contract expression in PHP syntax.
     * @throws UnsupportedException When the attribute does not have exactly one literal string argument.
     */
    private function expressionOf(Node\Attribute $attribute): string
    {
        $argument = count($attribute->args) === 1 ? $attribute->args[0] : null;

        return $argument instanceof Node\Arg && $this->isLiteralArgument($argument)
            ? $argument->value->value
            : throw new UnsupportedException('Contract requires one literal string.');
    }

    /**
     * Tells whether an argument is a plain literal string, positional or with an accepted name.
     *
     * @param Node\Arg $argument Attribute argument.
     * @return bool True for an acceptable literal string argument.
     */
    private function isLiteralArgument(Node\Arg $argument): bool
    {
        return !$argument->unpack && !$argument->byRef
            && ($argument->name === null || in_array($argument->name->toString(), $this->argumentNames(), true))
            && $argument->value instanceof Node\Scalar\String_;
    }
}
