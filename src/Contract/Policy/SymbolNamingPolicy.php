<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Policy;

/**
 * Names shared between source, contracts and solver symbols.
 */
class SymbolNamingPolicy
{
    /**
     * Returns the prefix of solver constants derived from parameters.
     *
     * @return string Symbol prefix.
     */
    public function prefix(): string
    {
        return 'v_';
    }

    /**
     * Returns the solver constant name for a parameter.
     *
     * @param string $parameter Parameter name without the dollar sign.
     * @return string Solver constant name.
     */
    public function symbolFor(string $parameter): string
    {
        return $this->prefix() . $parameter;
    }

    /**
     * Returns the solver constant for the result of one call evaluation.
     *
     * The name contains a character parameter names cannot, so it never collides with symbolFor().
     *
     * @param int $call One-based number of the call evaluation within the verified function.
     * @return string Solver constant name.
     */
    public function callResultSymbol(int $call): string
    {
        return $this->prefix() . 'call.' . $call;
    }

    /**
     * Returns the solver constant for the value of a variable at the head of an arbitrary loop iteration.
     *
     * The name contains a character parameter names cannot, so it never collides with symbolFor() or callResultSymbol().
     *
     * @param int $number One-based number of the constant among the loop constants of the verified function.
     * @param string $variable Variable name without the dollar sign.
     * @return string Solver constant name.
     */
    public function loopSymbol(int $number, string $variable): string
    {
        return $this->prefix() . 'loop.' . $number . '.' . $variable;
    }

    /**
     * Returns the solver constant of an instance method's receiver, which no parameter name can produce.
     *
     * @return string Solver constant name.
     */
    public function receiverSymbol(): string
    {
        return $this->prefix() . 'this';
    }

    /**
     * Returns the name prefix of the heap's solver constants.
     *
     * @return string Prefix.
     */
    public function heapPrefix(): string
    {
        return $this->prefix() . 'heap';
    }

    /**
     * Returns the contract variable that denotes the return value.
     *
     * @return string Variable name without the dollar sign.
     */
    public function resultVariable(): string
    {
        return 'result';
    }

    /**
     * Returns the pattern a parameter name must match to be usable as a solver symbol.
     *
     * @return string PCRE pattern.
     */
    public function namePattern(): string
    {
        return '/^[a-zA-Z_][a-zA-Z_0-9]*$/D';
    }

    /**
     * Tells whether a parameter name can be modelled.
     *
     * @param string $name Parameter name without the dollar sign.
     * @return bool True when valid and distinct from the result variable.
     */
    public function isValidParameter(string $name): bool
    {
        return preg_match($this->namePattern(), $name) === 1 && $name !== $this->resultVariable() && $name !== 'this';
    }
}
