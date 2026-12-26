<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PresenceData;
use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\VariablePolicy;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\OffsetReadableInterface;

/**
 * Shared basis of the constructs that test a variable or an element without requiring it to exist: isset(), empty() and ??.
 *
 * A variable is read only where the state establishes it as definitely initialized or definitely uninitialized;
 * a potentially initialized variable gives unknown, since a missing binding is never proof of absence.
 */
abstract class AbstractPresenceRule implements ExpressionRuleInterface
{
    /**
     * @param VariablePolicy $policy Policy deciding which names are locals.
     */
    public function __construct(private readonly VariablePolicy $policy) {}

    /**
     * Describes where a tested variable or element exists and its value there.
     *
     * An element `$container[$offset]` exists where its container exists and holds the offset; its offset is
     * evaluated as usual.
     *
     * @param Expr $node Tested expression.
     * @param array<string, ExpressionData> $variables Variable scope of the compilation.
     * @param ExpressionCompiler $compiler Compiler providing what the state establishes and compiling offsets.
     * @return PresenceData Existence condition, value and evaluation safety.
     * @throws UnsupportedException For other expressions, non-local and potentially initialized variables, and containers without offsets.
     */
    protected function presence(Expr $node, array $variables, ExpressionCompiler $compiler): PresenceData
    {
        $evaluated = $variables[ExpressionCompiler::evaluatedName($node)] ?? null;
        if ($evaluated !== null) {
            return PresenceData::present($evaluated);
        }

        return $node instanceof Expr\ArrayDimFetch && $node->dim !== null
            ? $this->elementPresence($this->presence($node->var, $variables, $compiler), $compiler->compile($node->dim, $variables))
            : $this->variablePresence($this->localName($node), $variables, $compiler);
    }

    /**
     * Describes a local variable by what the state establishes about its initialization.
     *
     * @param string $name Variable name without the dollar sign.
     * @param array<string, ExpressionData> $variables Variable scope of the compilation.
     * @param ExpressionCompiler $compiler Compiler providing what the state establishes.
     * @return PresenceData Present for an initialized variable, absent for an uninitialized one.
     * @throws UnsupportedException For a potentially initialized variable.
     */
    private function variablePresence(string $name, array $variables, ExpressionCompiler $compiler): PresenceData
    {
        return match ($compiler->initialization($name, $variables)) {
            InitializationEnum::Initialized => PresenceData::present($variables[$name]),
            InitializationEnum::Uninitialized => PresenceData::absent(),
            InitializationEnum::Potential => throw UnsupportedException::potentiallyInitialized($name),
        };
    }

    /**
     * Describes an element of a container through the container type's offset semantics.
     *
     * The offset is evaluated whether or not the container exists, so its safety is required either way.
     *
     * @param PresenceData $container Container presence.
     * @param ExpressionData $offset Offset value.
     * @return PresenceData Element presence; absent when the container never exists.
     * @throws UnsupportedException When the container's type has no offsets.
     */
    private function elementPresence(PresenceData $container, ExpressionData $offset): PresenceData
    {
        $value = $container->value;
        if ($value === null) {
            return PresenceData::absent(SmtBuilder::and($container->safe, $offset->safe));
        }

        $type = $value->sort;
        $element = $type instanceof OffsetReadableInterface
            ? $type->offsetValue($value, $offset)
            : throw new UnsupportedException("Unsupported offset test of {$type->name()}.");

        return new PresenceData(
            SmtBuilder::and($container->exists, $type->offsetExists($value, $offset)),
            $element->withoutSafety(),
            SmtBuilder::and($container->safe, $element->safe),
        );
    }

    /**
     * Returns the name of a statically named local variable.
     *
     * @param Expr $node Tested expression.
     * @return string Variable name without the dollar sign.
     * @throws UnsupportedException For any other expression.
     */
    private function localName(Expr $node): string
    {
        $name = $node instanceof Expr\Variable ? $node->name : null;

        return is_string($name) && $this->policy->isLocal($name)
            ? $name
            : throw new UnsupportedException("Unsupported operand of a presence test: {$node->getType()}.");
    }
}
