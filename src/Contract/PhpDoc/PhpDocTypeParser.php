<?php

declare(strict_types=1);

namespace PHPVerify\Contract\PhpDoc;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Analysis\Type\IntStringType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\Data\DeclaredTypeData;

/**
 * Parses a restricted PHPDoc type language into declared types; override scalars() or generic() to extend it.
 *
 * Supported are int, bool, string, `int|string` and its synonym array-key, `?T`, `T|null`, `list<T>`,
 * `non-empty-list<T>`, `array<T>`, `array<K, T>` and `non-empty-array<K, T>` with K one of int, string, array-key or
 * int|string, and enums of the source written with their fully qualified name, as in `list<\App\Suit>`. `int|string` declares any int or string, "5" included, not a stored key. Refinements of element types,
 * as in `list<list<int>>`, are not assumed; refinements of the outer type are.
 */
class PhpDocTypeParser
{
    private ?EnumModelsInterface $enums = null;

    /**
     * Returns a copy that supports fully qualified names of the given enums.
     *
     * @param EnumModelsInterface $enums Enums of the analysed source.
     * @return static Parser resolving enum names.
     */
    public function withEnums(EnumModelsInterface $enums): static
    {
        $copy = clone $this;
        $copy->enums = $enums;

        return $copy;
    }

    /**
     * Parses a type.
     *
     * @param string $type PHPDoc type.
     * @return DeclaredTypeData Declared type with its refinements.
     * @throws UnsupportedException For any type outside the supported language.
     */
    public function parse(string $type): DeclaredTypeData
    {
        $position = 0;
        $tokens = self::tokens($type);
        $declared = $this->union($tokens, $position, $type);

        return $position === count($tokens) && $declared instanceof DeclaredTypeData ? $declared : throw self::unsupported($type);
    }

    /**
     * Maps scalar type names to types.
     *
     * @return array<string, TypeInterface> Lower-case name mapped to type.
     */
    protected function scalars(): array
    {
        return ['int' => SortEnum::Int, 'bool' => SortEnum::Bool, 'string' => new ByteStringType()];
    }

    /**
     * Builds a generic array type from its name and parsed arguments.
     *
     * @param string $name Lower-case generic name.
     * @param list<DeclaredTypeData|string> $arguments Type arguments; the keyword null as a string.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData Declared array type.
     * @throws UnsupportedException For an unsupported generic or key type.
     */
    protected function generic(string $name, array $arguments, string $source): DeclaredTypeData
    {
        $value = end($arguments);
        if (!$value instanceof DeclaredTypeData) {
            throw self::unsupported($source);
        }

        $keys = count($arguments) === 2 ? $this->keys($arguments[0], $source) : null;
        $refinements = match (true) {
            $name === 'list' && count($arguments) === 1 => [PhpArraySmt::isList(...)],
            $name === 'non-empty-list' && count($arguments) === 1 => [PhpArraySmt::isList(...), self::nonEmpty(...)],
            $name === 'array' && count($arguments) <= 2 => [],
            $name === 'non-empty-array' && count($arguments) <= 2 => [self::nonEmpty(...)],
            default => throw self::unsupported($source),
        };
        $keyRefinement = $keys === null ? [] : [static fn (string $term): string => PhpArraySmt::keysAre($term, $keys)];

        return new DeclaredTypeData(new ArrayType($value->type), [...$refinements, ...$keyRefinement]);
    }

    /**
     * Interprets a key type argument.
     *
     * @param DeclaredTypeData|string $key Parsed key type, or a keyword.
     * @param string $source Whole type, for messages.
     * @return bool|null True for int keys, false for string keys, null for both.
     * @throws UnsupportedException For other key types.
     */
    private function keys(DeclaredTypeData|string $key, string $source): ?bool
    {
        return match (true) {
            !$key instanceof DeclaredTypeData => throw self::unsupported($source),
            $key->type->equals(new IntStringType()) => null,
            $key->type->equals(SortEnum::Int) => true,
            $key->type->equals(new ByteStringType()) => false,
            default => throw self::unsupported($source),
        };
    }

    /**
     * Parses a union of at most a type and null.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Current token, advanced past the union.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData|string Declared type, or the keyword null.
     * @throws UnsupportedException For other unions.
     */
    private function union(array $tokens, int &$position, string $source): DeclaredTypeData|string
    {
        $members = [$this->atom($tokens, $position, $source)];
        while (($tokens[$position] ?? null) === '|') {
            ++$position;
            $members[] = $this->atom($tokens, $position, $source);
        }

        $others = array_values(array_filter($members, static fn (DeclaredTypeData|string $member): bool => $member !== 'null'));

        return match (true) {
            count($members) === 1 => $members[0],
            count($members) === 2 && self::isIntStringUnion($members) => new DeclaredTypeData(new IntStringType()),
            count($members) === 2 && count($others) === 1 && $others[0] instanceof DeclaredTypeData => self::nullable($others[0]),
            default => throw self::unsupported($source),
        };
    }

    /**
     * Parses a nullable, named or generic type.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Current token, advanced past the type.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData|string Declared type, or the keyword null.
     * @throws UnsupportedException For unsupported names.
     */
    private function atom(array $tokens, int &$position, string $source): DeclaredTypeData|string
    {
        $token = strtolower($tokens[$position++] ?? '');
        if ($token === '?') {
            $inner = $this->atom($tokens, $position, $source);

            return $inner instanceof DeclaredTypeData ? self::nullable($inner) : throw self::unsupported($source);
        }

        if (($tokens[$position] ?? null) === '<') {
            return $this->generic($token, $this->arguments($tokens, $position, $source), $source);
        }

        $enum = str_starts_with($token, '\\') ? $this->enums?->find(substr($token, 1)) : null;

        return match (true) {
            $enum !== null => new DeclaredTypeData($enum),
            $token === 'null' => $token,
            $token === 'array-key' => new DeclaredTypeData(new IntStringType()),
            isset($this->scalars()[$token]) => new DeclaredTypeData($this->scalars()[$token]),
            default => throw self::unsupported($source),
        };
    }

    /**
     * Parses angle-bracketed, comma-separated type arguments.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Position of `<`, advanced past `>`.
     * @param string $source Whole type, for messages.
     * @return list<DeclaredTypeData|string> Arguments.
     * @throws UnsupportedException When the brackets are malformed.
     */
    private function arguments(array $tokens, int &$position, string $source): array
    {
        $arguments = [];
        do {
            ++$position;
            $arguments[] = $this->union($tokens, $position, $source);
        } while (($tokens[$position] ?? null) === ',');

        return ($tokens[$position++] ?? null) === '>' ? $arguments : throw self::unsupported($source);
    }

    /**
     * Tells whether two union members are int and string, in either order.
     *
     * @param list<DeclaredTypeData|string> $members Union members.
     * @return bool True for int|string.
     */
    private static function isIntStringUnion(array $members): bool
    {
        $types = array_map(static fn (DeclaredTypeData|string $member): ?string => $member instanceof DeclaredTypeData ? $member->type->name() : null, $members);
        sort($types);

        return $types === ['Int', 'String'];
    }

    /**
     * Makes a declared type nullable; its refinements apply where the value is not null.
     *
     * @param DeclaredTypeData $inner Non-null declared type.
     * @return DeclaredTypeData Nullable declared type.
     */
    private static function nullable(DeclaredTypeData $inner): DeclaredTypeData
    {
        $type = new NullableType($inner->type);
        $refinements = array_map(
            static fn (\Closure $refinement): \Closure => static fn (string $term): string => SmtBuilder::implies(
                SmtBuilder::not($type->nullness($term)),
                $refinement(SmtBuilder::nonNull($term)),
            ),
            $inner->refinements,
        );

        return new DeclaredTypeData($type, $refinements);
    }

    /**
     * Builds the condition that an array is not empty.
     *
     * @param string $term SMT array term.
     * @return string Boolean SMT term.
     */
    private static function nonEmpty(string $term): string
    {
        return SmtBuilder::apply('>', PhpArraySmt::count($term), '0');
    }

    /**
     * Splits a type into names and punctuation.
     *
     * @param string $type PHPDoc type.
     * @return list<string> Tokens.
     */
    private static function tokens(string $type): array
    {
        preg_match_all('/\\\\?[A-Za-z_][A-Za-z0-9_\-]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*|[<>,|?]|\S/', $type, $matches);

        return $matches[0];
    }

    /**
     * Builds the exception for an unsupported type.
     *
     * @param string $type Whole type.
     * @return UnsupportedException Exception.
     */
    private static function unsupported(string $type): UnsupportedException
    {
        return new UnsupportedException("Unsupported PHPDoc type: {$type}.");
    }
}
