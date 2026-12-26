<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\BoundedIntegerSemantics;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Null values, nullable declared types and their identity comparisons.
 */
final class NullabilityTest extends TestCase
{
    public function testNullableTypeNamesAndEquality(): void
    {
        $nullableInt = new NullableType(SortEnum::Int);

        self::assertSame('?Int', $nullableInt->name());
        self::assertSame('(Nullable Int)', $nullableInt->smtSort());
        self::assertTrue($nullableInt->equals(new NullableType(SortEnum::Int)));
        self::assertFalse($nullableInt->equals(new NullableType(SortEnum::Bool)));
        self::assertFalse($nullableInt->equals(SortEnum::Int));
        self::assertFalse(SortEnum::Int->equals($nullableInt));
        self::assertTrue((new NullType())->equals(new NullType()));
    }

    public function testNullableOfNullableIsRejected(): void
    {
        $this->expectException(UnsupportedException::class);

        new NullableType(new NullableType(SortEnum::Int));
    }

    public function testNullableOfNullIsRejected(): void
    {
        $this->expectException(UnsupportedException::class);

        new NullableType(new NullType());
    }

    public function testNullableAcceptsNullAndInnerValues(): void
    {
        $type = new NullableType(SortEnum::Int);

        self::assertSame('(as null (Nullable Int))', $type->accept(NullType::value())->term);
        self::assertSame('((as some (Nullable Int)) v_x)', $type->accept(new ExpressionData(SortEnum::Int, 'v_x'))->term);
        self::assertSame('v_y', $type->accept(new ExpressionData($type, 'v_y'))->term);

        $this->expectException(UnsupportedException::class);
        $type->accept(new ExpressionData(SortEnum::Bool, 'true'));
    }

    public function testNullableDomainConstrainsOnlyNonNullValues(): void
    {
        $domain = (new NullableType(SortEnum::Int))->domain('v_x', new BoundedIntegerSemantics());

        self::assertStringStartsWith('(or (= v_x (as null (Nullable Int))) ', $domain);
        self::assertStringContainsString('(some_value v_x)', $domain);
    }

    public function testUnwrapIsSafeOnlyForNonNullValues(): void
    {
        $type = new NullableType(SortEnum::Int);
        $value = $type->unwrap(new ExpressionData($type, 'v_x'));

        self::assertSame(SortEnum::Int, $value->sort);
        self::assertSame('(some_value v_x)', $value->term);
        self::assertSame('(not (= v_x (as null (Nullable Int))))', $value->safe);
    }

    #[DataProvider('cases')]
    public function testNullability(string $source, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->verify($source);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, VerificationStatus, 2?: string}>
     */
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;

        yield 'nullable parameter returned unchanged' => [self::fn('?int $x', '?int', 'return $x;', '$result === $x'), $verified];
        yield 'union with null parameter returned unchanged' => [self::fn('int|null $x', 'null|int', 'return $x;', '$result === $x'), $verified];
        yield 'null returned from a nullable function' => [self::fn('int $x', '?int', 'return null;', '$result === null'), $verified];
        yield 'int returned from a nullable function is not null' => [self::fn('int $x', '?int', 'return $x;', '$result !== null && $result === $x'), $verified];
        yield 'nullable parameter may be null' => [self::fn('?int $x', '?int', 'return $x;', '$result !== null'), $disproved];
        yield 'nullable parameter may be non-null' => [self::fn('?int $x', '?int', 'return $x;', '$result === null'), $disproved];
        yield 'precondition excluding null' => [self::fn('?int $x', '?int', 'return $x;', '$result !== null', '$x !== null'), $verified];
        yield 'null literal comparisons' => [self::fn('int $x', 'bool', 'return null === null;', '$result === true'), $verified];
        yield 'comparing a nullable value with an int' => [self::fn('?int $x', 'bool', 'return $x === 5;', '$result === ($x === 5)'), $verified];
        yield 'comparing an int with a nullable value' => [self::fn('?int $x', 'bool', 'return 5 !== $x;', '$result === ($x !== 5)'), $verified];
        yield 'nullable value equal to an int is not null' => [self::fn('?int $x', 'bool', 'return $x === 5;', '!$result || $x !== null'), $verified];
        yield 'local holding null' => [self::fn('int $x', '?int', '$y = null; return $y;', '$result === null'), $verified];
        yield 'nullable values of two types in one query' => [self::fn('?int $x, ?bool $b', 'bool', 'return $x === null && $b === null;', '$result === ($x === null && $b === null)'), $verified];
        yield 'nullable values of two types may both be null' => [self::fn('?int $x, ?bool $b', 'bool', 'return $x === null && $b === null;', '$result === false'), $disproved];
        yield 'nullable Boolean parameter' => [self::fn('?bool $b', '?bool', 'return $b;', '$result === $b'), $verified];
        yield 'arithmetic on a nullable value is unknown' => [self::fn('?int $x', 'int', 'return $x + 1;', 'true'), $unknown, 'Expected Int, got ?Int.'];
        yield 'returning null from an int function is unknown' => [self::fn('int $x', 'int', 'return null;', 'true'), $unknown, 'Expected Int, got null.'];
        yield 'returning a nullable value from an int function is unknown' => [self::fn('?int $x', 'int', 'return $x;', 'true'), $unknown, 'Expected Int, got ?Int.'];
        yield 'comparing incompatible types is unknown' => [self::fn('int $x', 'bool', 'return $x === true;', 'true'), $unknown, 'Expected Int, got Bool.'];
        yield 'comparing null with an int is unknown' => [self::fn('int $x', 'bool', 'return $x === null;', 'true'), $unknown, 'Expected Int, got null.'];
        yield 'union with other types is unknown' => [self::fn('int|bool $x', 'int', 'return 1;', 'true'), $unknown, 'Only int, bool, string, array, enum and final class types, optionally nullable, are supported.'];
        yield 'nullable variable in a loop keeps its type' => [self::fn('?int $x', '?int', <<<'PHP'
            $i = 0; $y = $x;
            /** @invariant $i >= 0 && $i <= 3 && $y === $x @variant 3 - $i */
            while ($i < 3) { $y = $x; $i++; }
            return $y;
            PHP, '$result === $x'), $verified];
        yield 'null replaced by an int in a loop is unknown' => [self::fn('int $x', 'int', <<<'PHP'
            $i = 0; $y = null;
            /** @invariant $i >= 0 @variant 3 - $i */
            while ($i < 3) { $y = $i; $i++; }
            return 0;
            PHP, 'true'), $unknown, 'changes from null to Int'];
    }

    public function testCallsPassAndReturnNullableValues(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function identity(?int $x): ?int { return $x; }
            #[\PHPVerify\Ensures('$result === null')]
            function none(int $a): ?int { return identity(null); }
            #[\PHPVerify\Ensures('$result === $a')]
            function some(int $a): ?int { return identity($a); }
            PHP;

        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source);

        self::assertSame(
            ['identity' => VerificationStatus::Verified, 'none' => VerificationStatus::Verified, 'some' => VerificationStatus::Verified],
            array_combine(array_map(static fn (VerificationResult $result): string => $result->name, $results), array_map(static fn (VerificationResult $result): VerificationStatus => $result->status, $results)),
        );
    }

    /**
     * @param list<int|null> $inputs Arguments to try.
     */
    #[DataProvider('phpCases')]
    public function testModelAgreesWithPhp(string $body, string $ensures, array $inputs, VerificationStatus $expected): void
    {
        $function = eval("return static function (?int \$x): ?int { {$body} };");
        $predicate = eval('return static function (?int $x, ?int $result): bool { return ' . $ensures . '; };');
        $holds = array_map(static fn (?int $input): bool => $predicate($input, $function($input)), $inputs);

        self::assertSame($expected === VerificationStatus::Verified, !in_array(false, $holds, true));
        self::assertSame($expected, $this->verify(self::fn('?int $x', '?int', $body, $ensures))->status);
    }

    /**
     * @return iterable<string, array{string, string, list<int|null>, VerificationStatus}>
     */
    public static function phpCases(): iterable
    {
        $inputs = [null, 0, 5, -3];

        yield 'identity' => ['return $x;', '$result === $x', $inputs, VerificationStatus::Verified];
        yield 'null when zero' => ['if ($x === 0) { return null; } return $x;', '$result !== 0', $inputs, VerificationStatus::Verified];
        yield 'null is not zero' => ['if ($x === null) { return 0; } return $x;', '$result !== null', $inputs, VerificationStatus::Verified];
        yield 'identity may be null' => ['return $x;', '$result !== null', $inputs, VerificationStatus::Disproved];
    }

    private static function fn(string $parameters, string $return, string $body, string $ensures, ?string $requires = null): string
    {
        $precondition = $requires === null ? '' : "#[\\PHPVerify\\Requires('{$requires}')]\n";

        return "<?php\n{$precondition}#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction subject({$parameters}): {$return} {\n{$body}\n}\n";
    }

    private function verify(string $source): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source);
        self::assertCount(1, $results);

        return $results[0];
    }
}
