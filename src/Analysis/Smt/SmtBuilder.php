<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Smt;

/**
 * Builds SMT-LIB terms; syntax is fixed by the SMT-LIB standard, so this class holds no policy.
 */
final class SmtBuilder
{
    /**
     * Returns the SMT-LIB true literal.
     *
     * @return string Term that always holds.
     */
    public static function true(): string
    {
        return 'true';
    }

    /**
     * Returns the SMT-LIB false literal.
     *
     * @return string Term that never holds.
     */
    public static function false(): string
    {
        return 'false';
    }

    /**
     * Builds a conjunction, dropping trivially true operands.
     *
     * @param string ...$terms Boolean terms.
     * @return string Conjunction, or true when no operand remains.
     */
    public static function and(string ...$terms): string
    {
        return self::fold('and', self::true(), $terms);
    }

    /**
     * Builds a disjunction, dropping trivially false operands.
     *
     * @param string ...$terms Boolean terms.
     * @return string Disjunction, or false when no operand remains.
     */
    public static function or(string ...$terms): string
    {
        return self::fold('or', self::false(), $terms);
    }

    /**
     * Negates a term, simplifying literal operands.
     *
     * @param string $term Boolean term.
     * @return string Negated term.
     */
    public static function not(string $term): string
    {
        return match ($term) {
            self::true() => self::false(),
            self::false() => self::true(),
            default => self::apply('not', $term),
        };
    }

    /**
     * Builds an implication, simplifying a trivially true conclusion.
     *
     * @param string $premise Boolean premise.
     * @param string $conclusion Boolean conclusion.
     * @return string Implication term.
     */
    public static function implies(string $premise, string $conclusion): string
    {
        return $conclusion === self::true() ? self::true() : self::apply('=>', $premise, $conclusion);
    }

    /**
     * Binds a name to a value within a body, so the body can refer to the value without repeating it.
     *
     * @param string $name Bound symbol; it must not occur free in the value's context.
     * @param string $value Term bound to the name.
     * @param string $body Term in which the name denotes the value.
     * @return string SMT let term.
     */
    public static function let(string $name, string $value, string $body): string
    {
        return '(let ((' . $name . ' ' . $value . ')) ' . $body . ')';
    }

    /**
     * Formats an integer as an SMT-LIB numeral.
     *
     * @param int $value Integer value.
     * @return string Non-negative numeral or negation of one.
     */
    public static function integer(int $value): string
    {
        return $value < 0 ? self::apply('-', substr((string) $value, 1)) : (string) $value;
    }

    /**
     * Applies an SMT-LIB operator to operands.
     *
     * @param string $operator SMT-LIB function symbol.
     * @param string ...$operands Operand terms.
     * @return string Application term.
     */
    public static function apply(string $operator, string ...$operands): string
    {
        return '(' . implode(' ', [$operator, ...$operands]) . ')';
    }

    /**
     * Combines operands with an associative operator, removing its neutral element.
     *
     * @param string $operator SMT-LIB function symbol.
     * @param string $neutral Neutral element of the operator.
     * @param list<string> $terms Operand terms.
     * @return string Combined term.
     */
    private static function fold(string $operator, string $neutral, array $terms): string
    {
        $terms = array_values(array_filter($terms, static fn (string $term): bool => $term !== $neutral));

        return match (count($terms)) {
            0 => $neutral,
            1 => $terms[0],
            default => self::apply($operator, ...$terms),
        };
    }
}
