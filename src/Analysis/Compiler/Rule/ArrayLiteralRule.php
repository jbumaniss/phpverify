<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * Compiles array literals by storing their items in order into the empty array, as PHP builds them.
 *
 * Items may have int or string keys or none; a later item with the same key replaces the value in place.
 * The values must share a type, optionally nullable; references and spreads are not supported.
 */
class ArrayLiteralRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts array literals.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `[...]` and `array(...)`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\Array_;
    }

    /**
     * Lists each item's key and value, in order.
     *
     * @param Expr $node Array literal node.
     * @return list<Expr> Keys and values in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return self::operands(self::items($node));
    }

    /**
     * Stores every item into the empty array.
     *
     * @param Expr $node Array literal node.
     * @param array<string, ExpressionData> $variables Variable scope for the items.
     * @param ExpressionCompiler $compiler Compiler for the items.
     * @return ExpressionData Array value.
     * @throws UnsupportedException For references, spreads, unsupported keys or values without a common type.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $items = self::items($node);
        $compiled = $compiler->compileOperands(self::operands($items), $variables);
        $array = new ExpressionData(ArrayType::empty(), PhpArraySmt::empty(ArrayType::empty()->value->smtSort()));
        if ($items === []) {
            return $array;
        }

        $entries = [];
        foreach ($items as $item) {
            $entries[] = [$item->key === null ? null : array_shift($compiled), array_shift($compiled)];
        }

        $type = new ArrayType(self::commonType(array_map(static fn (array $entry): ExpressionData => $entry[1], $entries)));
        $array = $type->accept($array);
        foreach ($entries as [$key, $value]) {
            $array = $type->writeOffset($array, $key, $value);
        }

        return $array;
    }

    /**
     * Returns the items of a literal, rejecting references, spreads and omitted items.
     *
     * @param Expr $node Array literal node.
     * @return list<ArrayItem> Items in order.
     * @throws UnsupportedException For an unsupported item.
     */
    private static function items(Expr $node): array
    {
        $items = $node instanceof Expr\Array_ ? $node->items : [];
        foreach ($items as $item) {
            if (!$item instanceof ArrayItem || $item->byRef || $item->unpack) {
                throw new UnsupportedException('Unsupported array item: references, spreads and omitted items are not supported.');
            }
        }

        return array_values($items);
    }

    /**
     * Lists the keys and values of items in evaluation order.
     *
     * @param list<ArrayItem> $items Items.
     * @return list<Expr> Operands.
     */
    private static function operands(array $items): array
    {
        $operands = [];
        foreach ($items as $item) {
            array_push($operands, ...array_filter([$item->key, $item->value]));
        }

        return $operands;
    }

    /**
     * Returns the first candidate type every value converts to: a value's type, or its nullable form.
     *
     * @param non-empty-list<ExpressionData> $values Item values.
     * @return TypeInterface Element type.
     * @throws UnsupportedException When the values have no common type.
     */
    private static function commonType(array $values): TypeInterface
    {
        $candidates = [];
        foreach ($values as $value) {
            $type = $value->sort;
            $candidates[] = $type;
            if (!$type instanceof NullType && !$type instanceof NullableType) {
                $candidates[] = new NullableType($type);
            }
        }

        foreach ($candidates as $candidate) {
            if (array_filter($values, static fn (ExpressionData $value): bool => !$value->convertsTo($candidate)) === []) {
                return $candidate;
            }
        }

        throw new UnsupportedException('Unsupported array literal: its values have no common type.');
    }
}
