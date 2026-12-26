<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * Compiles reads of declared instance properties (`$object->property`) from the heap of the evaluated state, and of
 * the name and backing value of enum cases, which are constants of the case.
 *
 * The read is safe only where the receiver is not null, which PHP answers with a warning, and the property is
 * initialized, which PHP answers with an error. A safe read records what PHP guarantees about the value: it has
 * the declared type and, as a reference, denotes an existing object, well-formed if its class is trusted.
 */
class PropertyFetchRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts property reads with a literal name.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `$object->name`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\PropertyFetch && $node->name instanceof Identifier;
    }

    /**
     * Lists the receiver, which PHP evaluates before reading the property.
     *
     * @param Expr $node Property read.
     * @return list<Expr> Receiver expression.
     */
    public function evaluationOrder(Expr $node): array
    {
        return $node instanceof Expr\PropertyFetch ? [$node->var] : [];
    }

    /**
     * Reads the property from the current heap, or from the case.
     *
     * @param Expr $node Property read.
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     * @param ExpressionCompiler $compiler Compiler providing the heap and access rules.
     * @return ExpressionData Property value, safe where the receiver is an object whose property is initialized.
     * @throws UnsupportedException For receivers that are not objects, undeclared or inaccessible properties, or where no heap is available.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Expr\PropertyFetch && $node->name instanceof Identifier);
        $receiver = $compiler->compile($node->var, $variables);
        $enum = EnumType::of($receiver->sort);
        if ($enum !== null) {
            return $enum->property(self::reference($receiver), $node->name->toString());
        }

        $property = self::property($receiver, $node->name->toString(), $compiler);
        $heap = $compiler->heaps()->current() ?? throw new UnsupportedException("Unsupported read of \${$property->name}: object state is not available here.");
        $reference = self::reference($receiver);
        $value = new ExpressionData(
            $property->type,
            $heap->read($property, $reference->term),
            SmtBuilder::and($reference->safe, $heap->isInitialized($property, $reference->term)),
        );
        $compiler->heaps()->observe();
        $compiler->heaps()->assume(SmtBuilder::implies($value->safe, $compiler->heaps()->valueFacts($value->withoutSafety(), $heap, $compiler->integers())));

        return $value;
    }

    /**
     * Resolves the read property of a receiver's class, recording that the analysis reasons about its objects.
     *
     * @param ExpressionData $receiver Receiver value.
     * @param string $name Property name.
     * @param ExpressionCompiler $compiler Compiler deciding access.
     * @return PropertyModelData Declared, readable property.
     * @throws UnsupportedException For receivers that are not objects, undeclared or inaccessible properties.
     */
    public static function property(ExpressionData $receiver, string $name, ExpressionCompiler $compiler): PropertyModelData
    {
        $type = ObjectType::of($receiver->sort) ?? throw new UnsupportedException("Unsupported property access on {$receiver->sort->name()}.");
        $class = $type->model();
        $property = $class->property($name) ?? throw new UnsupportedException("Unsupported access to undeclared property {$class->name}::\${$name}.");
        $compiler->heaps()->touch($class);

        return $compiler->allowsRead($property)
            ? $property
            : throw new UnsupportedException("Unsupported access to {$property->visibility->keyword()} property {$class->name}::\${$name}.");
    }

    /**
     * Resolves the written property of a receiver's class. PHP allows no property to be written where it cannot be read.
     *
     * @param ExpressionData $receiver Receiver value.
     * @param string $name Property name.
     * @param ExpressionCompiler $compiler Compiler deciding access.
     * @return PropertyModelData Declared, writable property.
     * @throws UnsupportedException For receivers that are not objects, undeclared properties or ones not writable here.
     */
    public static function writableProperty(ExpressionData $receiver, string $name, ExpressionCompiler $compiler): PropertyModelData
    {
        $property = self::property($receiver, $name, $compiler);
        if (!$compiler->allowsWrite($property)) {
            $readonly = $property->readonly ? 'readonly ' : '';
            $class = ObjectType::of($receiver->sort)?->name();
            throw new UnsupportedException("Unsupported write to {$property->setVisibility->keyword()}(set) {$readonly}property {$class}::\${$name}: it is not writable here.");
        }

        return $property;
    }

    /**
     * Returns the reference of a receiver, safe only where it is not null.
     *
     * @param ExpressionData $receiver Object or enum case, or a nullable one.
     * @return ExpressionData Reference to an object, or the case.
     */
    public static function reference(ExpressionData $receiver): ExpressionData
    {
        return $receiver->sort instanceof NullableType ? $receiver->sort->unwrap($receiver) : $receiver;
    }
}
