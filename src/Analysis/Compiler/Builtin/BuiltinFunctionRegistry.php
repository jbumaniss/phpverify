<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

/**
 * The supported global PHP functions, by name; pass a list or override defaultFunctions() to change them.
 */
class BuiltinFunctionRegistry
{
    /** @var array<string, BuiltinFunctionInterface> */
    private readonly array $functions;

    /**
     * @param list<BuiltinFunctionInterface>|null $functions Supported functions; null uses defaultFunctions(). A later entry replaces an earlier one of the same name.
     */
    public function __construct(?array $functions = null)
    {
        $byName = [];
        foreach ($functions ?? $this->defaultFunctions() as $function) {
            $byName[strtolower($function->name())] = $function;
        }

        $this->functions = $byName;
    }

    /**
     * Returns the implementation of a global function.
     *
     * @param string $name Function name without namespace, in any case.
     * @return BuiltinFunctionInterface|null Implementation, or null when the function is not supported.
     */
    public function find(string $name): ?BuiltinFunctionInterface
    {
        return $this->functions[strtolower($name)] ?? null;
    }

    /**
     * Lists the built-in functions; override to add or replace functions.
     *
     * @return list<BuiltinFunctionInterface> Supported functions.
     */
    protected function defaultFunctions(): array
    {
        return [
            new IntdivFunction(),
            new AbsFunction(),
            new MinMaxFunction('min'),
            new MinMaxFunction('max'),
            new StrlenFunction(),
            ...StringPredicateFunction::defaults(),
            new CountFunction(),
            new ArrayKeyExistsFunction(),
            new ArrayKeyExistsFunction('key_exists'),
            new ArrayIsListFunction(),
        ];
    }
}
