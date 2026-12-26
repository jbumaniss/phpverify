<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Analysis\Type\ClassModelsInterface;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Contract\Data\DeclaredTypeData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\PhpDoc\PhpDocReader;
use PHPVerify\Contract\Policy\SymbolNamingPolicy;

/**
 * Builds the symbolic signature of a supported function declaration.
 */
class SignatureReader
{
    /**
     * @param TypeMapper $types Maps declared types to sorts.
     * @param SymbolNamingPolicy $naming Shared symbol and result names.
     */
    public function __construct(
        private TypeMapper $types = new TypeMapper(),
        private readonly SymbolNamingPolicy $naming = new SymbolNamingPolicy(),
        private readonly PhpDocReader $documentation = new PhpDocReader(),
    ) {}

    /**
     * Returns the type mapper, which class registries share to map property types.
     *
     * @return TypeMapper Type mapper.
     */
    public function types(): TypeMapper
    {
        return $this->types;
    }

    /**
     * Returns a copy that maps class names to the object types of the given classes.
     *
     * @param ClassModelsInterface $classes Classes of the analysed source.
     * @return static Reader resolving class types.
     */
    public function withClasses(ClassModelsInterface $classes): static
    {
        $copy = clone $this;
        $copy->types = $this->types->withClasses($classes);

        return $copy;
    }

    /**
     * Returns a copy that maps enum names to the types of the given enums.
     *
     * @param EnumModelsInterface $enums Enums of the analysed source.
     * @return static Reader resolving enum types.
     */
    public function withEnums(EnumModelsInterface $enums): static
    {
        $copy = clone $this;
        $copy->types = $this->types->withEnums($enums);

        return $copy;
    }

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
     * @param IntegerSemanticsInterface $integers Program integer semantics that define the parameter domains.
     * @return SignatureData Symbolic signature.
     * @throws UnsupportedException When the declaration is outside the supported subset.
     */
    public function read(Stmt\Function_|Stmt\ClassMethod $function, IntegerSemanticsInterface $integers): SignatureData
    {
        $this->assertSupported($function, $integers);

        return $this->readDeclaration($function, $integers);
    }

    /**
     * Reads the signature of a declaration that need not have a body, such as an interface method whose contract
     * implementations are checked against.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function or method declaration.
     * @param IntegerSemanticsInterface $integers Program integer semantics that define the parameter domains.
     * @return SignatureData Symbolic signature.
     * @throws UnsupportedException When a type or parameter is outside the supported subset.
     */
    public function readDeclaration(Stmt\Function_|Stmt\ClassMethod $function, IntegerSemanticsInterface $integers): SignatureData
    {
        $doc = $function->getDocComment()?->getText();
        $documented = $this->documentation->parameters($doc);
        $types = $function instanceof Stmt\ClassMethod ? $this->types->within($function) : $this->types;
        $returnDeclaration = match (true) {
            self::isConstructor($function) => new DeclaredTypeData(new NullType()),
            self::returnsNothing($function) => new DeclaredTypeData(new VoidType()),
            default => $types->declared($function->returnType, $this->documentation->returnType($doc)),
        };
        $returnSort = $returnDeclaration->type;
        $parameters = [];
        $symbols = [];
        $domain = [];
        $declarations = [];
        $defaults = [];

        foreach ($function->params as $parameter) {
            $name = $this->parameterName($parameter, $parameters);
            $declarations[$name] = $types->declared($parameter->type, $documented[$name] ?? null);
            $sort = $declarations[$name]->type;
            $symbol = $this->naming->symbolFor($name);
            $parameters[$name] = new ExpressionData($sort, $symbol);
            $symbols[$symbol] = $sort->smtSort();
            $domain[] = $sort->domain($symbol, $integers);
            if ($parameter->default !== null) {
                $defaults[$name] = $this->defaultOf($parameter->default, $sort);
            }
        }

        return new SignatureData($parameters, $symbols, $domain, $returnSort, $declarations, $returnDeclaration, $defaults);
    }

    /**
     * Returns the default of a parameter whose declared type is its actual type.
     *
     * @param Node\Expr $default Default value.
     * @param TypeInterface $type Declared parameter type.
     * @return Node\Expr The default.
     * @throws UnsupportedException When the default null makes PHP widen a type that does not declare it.
     */
    private function defaultOf(Node\Expr $default, TypeInterface $type): Node\Expr
    {
        $null = $default instanceof Node\Expr\ConstFetch && $default->name->toLowerString() === 'null';

        return !$null || $type instanceof NullableType || $type instanceof NullType
            ? $default
            : throw new UnsupportedException("Unsupported default null of a parameter of type {$type->name()}: declare the type nullable.");
    }

    /**
     * Rejects declarations the model cannot represent.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param IntegerSemanticsInterface $integers Program integer semantics.
     * @throws UnsupportedException For abstract or by-reference functions, or an unsupported host.
     */
    protected function assertSupported(Stmt\Function_|Stmt\ClassMethod $function, IntegerSemanticsInterface $integers): void
    {
        if (!$integers->isSupportedByHost() || $function->byRef || $function->stmts === null) {
            throw new UnsupportedException('Only concrete, non-reference functions and methods on 64-bit PHP are supported.');
        }
    }

    /**
     * Tells whether a declaration is a constructor, whose signature has no return type and whose result is null.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function or method declaration.
     * @return bool True for `__construct` methods.
     */
    public static function isConstructor(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        return $function instanceof Stmt\ClassMethod && !$function->isStatic() && $function->name->toLowerString() === '__construct';
    }

    /**
     * Tells whether a declaration has the return type `void`, which is not the type of any parameter or property.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function or method declaration.
     * @return bool True for void functions.
     */
    private static function returnsNothing(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        return $function->returnType instanceof Node\Identifier && $function->returnType->toLowerString() === 'void';
    }

    /**
     * Returns the validated name of a parameter.
     *
     * @param Node\Param $parameter Parameter declaration.
     * @param array<string, ExpressionData> $seen Parameters already read.
     * @return string Parameter name without the dollar sign.
     * @throws UnsupportedException For invalid, duplicate, by-reference or variadic parameters.
     */
    protected function parameterName(Node\Param $parameter, array $seen): string
    {
        $name = $parameter->var instanceof Node\Expr\Variable ? $parameter->var->name : null;
        $plain = !$parameter->byRef && !$parameter->variadic;

        return is_string($name) && $plain && $this->naming->isValidParameter($name) && !isset($seen[$name])
            ? $name
            : throw new UnsupportedException('Unsupported parameter declaration.');
    }
}
