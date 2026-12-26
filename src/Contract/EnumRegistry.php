<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\EnumModelData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Analysis\Type\EnumType;

/**
 * The enums declared at top level or in namespaces of the analysed source.
 */
class EnumRegistry implements EnumModelsInterface
{
    /** @var array<string, Stmt\Enum_|null> */
    private array $declarations = [];

    /** @var array<int, string> */
    private array $enumOfMethod = [];

    /** @var array<string, EnumType> */
    private array $types = [];

    /**
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     */
    public function __construct(array $nodes)
    {
        foreach ($nodes as $node) {
            $this->index($node);
        }
    }

    /** @inheritDoc */
    public function find(string $key): ?EnumType
    {
        if (!array_key_exists($key, $this->declarations)) {
            return null;
        }

        return $this->types[$key] ??= new EnumType($this->build($key, $this->declarations[$key] ?? throw new UnsupportedException("Unsupported enum {$key}: the enum is declared more than once.")));
    }

    /** @inheritDoc */
    public function declaring(Stmt\ClassMethod $method): ?EnumType
    {
        $key = $this->enumOfMethod[spl_object_id($method)] ?? null;

        return $key === null ? null : $this->find($key);
    }

    /**
     * Returns the declaration of an enum.
     *
     * @param string $key Lower-case fully qualified name.
     * @return Stmt\Enum_|null Declaration, or null when the source does not declare exactly one enum of that name.
     */
    public function declaration(string $key): ?Stmt\Enum_
    {
        return $this->declarations[$key] ?? null;
    }

    /**
     * Returns the declaration of the enum declaring a method.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return Stmt\Enum_|null Declaration, or null when no enum declared once declares it.
     */
    public function declarationOf(Stmt\ClassMethod $method): ?Stmt\Enum_
    {
        return $this->declaration($this->enumOfMethod[spl_object_id($method)] ?? '');
    }

    /**
     * Lists the methods of a name that enums of the source declare.
     *
     * @param string $name Method name in any case.
     * @return list<Stmt\ClassMethod> Methods of enums declared once.
     */
    public function methodsNamed(string $name): array
    {
        return array_values(array_filter(array_map(static fn (?Stmt\Enum_ $enum): ?Stmt\ClassMethod => $enum?->getMethod($name), $this->declarations)));
    }

    /**
     * Tells whether the source declares no enum.
     *
     * @return bool True without enums.
     */
    public function isEmpty(): bool
    {
        return $this->declarations === [];
    }

    /**
     * Explains why an enum declaration is not supported; override to admit or reject further features.
     *
     * @param Stmt\Enum_ $declaration Enum declaration.
     * @return string|null Reason, or null when the declaration is supported.
     */
    protected function unsupportedDeclaration(Stmt\Enum_ $declaration): ?string
    {
        return $declaration->getTraitUses() !== [] ? 'traits are not supported' : null;
    }

    /**
     * Builds the model of a declared enum.
     *
     * @param string $key Lower-case fully qualified enum name.
     * @param Stmt\Enum_ $declaration Enum declaration.
     * @return EnumModelData Cases in declaration order.
     * @throws UnsupportedException When the declaration or a backing value is not supported.
     */
    private function build(string $key, Stmt\Enum_ $declaration): EnumModelData
    {
        $name = $declaration->namespacedName?->toString() ?? $key;
        $reason = $this->unsupportedDeclaration($declaration);
        if ($reason !== null) {
            throw new UnsupportedException("Unsupported enum {$name}: {$reason}.");
        }

        $cases = [];
        foreach ($declaration->stmts as $case) {
            if ($case instanceof Stmt\EnumCase) {
                $value = $this->backingValue($name, $declaration, $case);
                if (array_key_exists($case->name->toString(), $cases) || ($value !== null && in_array($value, $cases, true))) {
                    throw new UnsupportedException("Unsupported enum {$name}: case {$case->name->toString()} repeats a name or value.");
                }
                $cases[$case->name->toString()] = $value;
            }
        }
        $backing = match ($declaration->scalarType?->toLowerString()) {
            null => null,
            'int' => SortEnum::Int,
            default => new ByteStringType(),
        };

        return new EnumModelData($key, $name, $backing, $cases);
    }

    /**
     * Evaluates the backing value of a case, a constant expression of the enum's scalar type.
     *
     * @param string $enum Enum name for messages.
     * @param Stmt\Enum_ $declaration Enum declaration.
     * @param Stmt\EnumCase $case Case.
     * @return int|string|null Value, or null for a case of a unit enum.
     * @throws UnsupportedException When the value is missing, not of the type or uses constants.
     */
    private function backingValue(string $enum, Stmt\Enum_ $declaration, Stmt\EnumCase $case): int|string|null
    {
        try {
            $value = $case->expr === null ? null : (new ConstExprEvaluator())->evaluateSilently($case->expr);
        } catch (ConstExprEvaluationException) {
            throw new UnsupportedException("Unsupported enum {$enum}: the value of case {$case->name->toString()} is not a supported constant expression.");
        }
        $valid = match ($declaration->scalarType?->toLowerString()) {
            null => $case->expr === null,
            'int' => is_int($value),
            'string' => is_string($value),
            default => false,
        };

        return $valid && ($value === null || is_int($value) || is_string($value))
            ? $value
            : throw new UnsupportedException("Unsupported enum {$enum}: the value of case {$case->name->toString()} does not match the enum's type.");
    }

    /**
     * Indexes the enums declared at top level or in namespaces; a name declared twice is ambiguous.
     *
     * @param Node $node Top-level node.
     */
    private function index(Node $node): void
    {
        if ($node instanceof Stmt\Namespace_) {
            array_map($this->index(...), $node->stmts);
        } elseif ($node instanceof Stmt\Enum_ && $node->namespacedName !== null) {
            $key = $node->namespacedName->toLowerString();
            $this->declarations[$key] = array_key_exists($key, $this->declarations) ? null : $node;
            foreach ($node->getMethods() as $method) {
                $this->enumOfMethod[spl_object_id($method)] = $key;
            }
        }
    }
}
