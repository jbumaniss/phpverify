<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\IntegerModelPolicy;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\Policy\SymbolNamingPolicy;

/**
 * Builds the symbolic signature of a supported function declaration.
 */
class SignatureReader
{
    /**
     * @param TypeMapper $types Maps declared types to sorts.
     * @param SymbolNamingPolicy $naming Shared symbol and result names.
     * @param IntegerModelPolicy $integers Integer range for parameter domains.
     */
    public function __construct(
        private readonly TypeMapper $types = new TypeMapper(),
        private readonly SymbolNamingPolicy $naming = new SymbolNamingPolicy(),
        private readonly IntegerModelPolicy $integers = new IntegerModelPolicy(),
    ) {}

    /**
     * Returns the shared naming policy.
     *
     * @return SymbolNamingPolicy Symbol and result names.
     */
    public function naming(): SymbolNamingPolicy
    {
        return $this->naming;
    }

    /**
     * Reads parameters and return type into a symbolic signature.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return SignatureData Symbolic signature.
     * @throws UnsupportedException When the declaration is outside the supported subset.
     */
    public function read(Stmt\Function_|Stmt\ClassMethod $function): SignatureData
    {
        $this->assertSupported($function);
        $returnSort = $this->types->sortFor($function->returnType);
        $parameters = [];
        $symbols = [];
        $domain = [];

        foreach ($function->params as $parameter) {
            $name = $this->parameterName($parameter, $parameters);
            $sort = $this->types->sortFor($parameter->type);
            $symbol = $this->naming->symbolFor($name);
            $parameters[$name] = new ExpressionData($sort, $symbol);
            $symbols[$symbol] = $sort->smtName();
            $domain[] = $this->integers->domain($sort, $symbol);
        }

        return new SignatureData($parameters, $symbols, $domain, $returnSort);
    }

    /**
     * Rejects declarations the model cannot represent.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @throws UnsupportedException For abstract, by-reference or instance methods, or an unsupported host.
     */
    protected function assertSupported(Stmt\Function_|Stmt\ClassMethod $function): void
    {
        $instanceMethod = $function instanceof Stmt\ClassMethod && !$function->isStatic();
        if (!$this->integers->isSupportedByHost() || $function->byRef || $function->stmts === null || $instanceMethod) {
            throw new UnsupportedException('Only concrete, non-reference functions and static methods on 64-bit PHP are supported.');
        }
    }

    /**
     * Returns the validated name of a parameter.
     *
     * @param Node\Param $parameter Parameter declaration.
     * @param array<string, ExpressionData> $seen Parameters already read.
     * @return string Parameter name without the dollar sign.
     * @throws UnsupportedException For invalid, duplicate, by-reference, variadic or defaulted parameters.
     */
    protected function parameterName(Node\Param $parameter, array $seen): string
    {
        $name = $parameter->var instanceof Node\Expr\Variable ? $parameter->var->name : null;
        $plain = !$parameter->byRef && !$parameter->variadic && $parameter->default === null;

        return is_string($name) && $plain && $this->naming->isValidParameter($name) && !isset($seen[$name])
            ? $name
            : throw new UnsupportedException('Unsupported parameter declaration.');
    }
}
