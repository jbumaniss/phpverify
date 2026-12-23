<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Contracts over arrays: counts, elements, key existence, identity, declared refinements and their composition across calls.
 */
final class CollectionContractTest extends TestCase
{
    /**
     * @param array<string, VerificationStatus> $expected Expected status per function.
     */
    #[DataProvider('cases')]
    public function testCollectionContracts(string $source, array $expected, ?string $message = null): void
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify("<?php\n" . $source);
        $statuses = [];
        $messages = [];
        foreach ($results as $result) {
            $statuses[$result->name] = $result->status;
            $messages[] = $result->message;
        }

        self::assertSame($expected, $statuses, implode("\n", $messages));
        if ($message !== null) {
            self::assertStringContainsString($message, implode("\n", $messages));
        }
    }

    /**
     * @return iterable<string, array{string, array<string, VerificationStatus>, 2?: string}>
     */
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;

        yield 'elements in pre- and postconditions' => [<<<'PHP'
            /** @param list<int> $a */
            #[\PHPVerify\Requires('\count($a) >= 2 && $a[0] < 1000 && $a[0] > -1000 && $a[1] < 1000 && $a[1] > -1000')]
            #[\PHPVerify\Ensures('$result === $a[0] + $a[1]')]
            function sumTwo(array $a): int { return $a[0] + $a[1]; }
            PHP, ['sumTwo' => $verified]];
        yield 'an element that may be missing makes the postcondition undefined' => [<<<'PHP'
            /** @param list<int> $a */
            #[\PHPVerify\Ensures('$result === $a[0]')]
            function first(array $a): int { return 0; }
            PHP, ['first' => $unknown], 'Cannot establish contract well-definedness.'];
        yield 'an element that may be missing makes the precondition undefined' => [<<<'PHP'
            /** @param list<int> $a */
            #[\PHPVerify\Requires('$a[0] > 0')]
            #[\PHPVerify\Ensures('true')]
            function positive(array $a): int { return 0; }
            PHP, ['positive' => $unknown], 'Cannot establish contract well-definedness.'];
        yield 'key existence and coalescing in contracts' => [<<<'PHP'
            /** @param array<string, int> $m */
            #[\PHPVerify\Ensures('$result === ($m["k"] ?? 0) || !\array_key_exists("k", $m)')]
            function lookup(array $m): int { return $m["k"] ?? 0; }
            PHP, ['lookup' => $verified]];
        yield 'appending to a string-keyed map' => [<<<'PHP'
            /**
             * @param array<string, int> $m
             * @return array<int|string, int>
             */
            #[\PHPVerify\Ensures('\count($result) === \count($m) + 1')]
            function push(array $m, int $x): array { $m[] = $x; return $m; }
            PHP, ['push' => $verified]];
        yield 'a string-keyed parameter may have a later next free key' => [<<<'PHP'
            /**
             * @param array<string, int> $m
             * @return array<int|string, int>
             */
            #[\PHPVerify\Ensures('\array_key_exists(0, $result)')]
            function push(array $m, int $x): array { $m[] = $x; return $m; }
            PHP, ['push' => $disproved]];
        yield 'identity of arrays in contracts' => [<<<'PHP'
            /**
             * @param list<int> $a
             * @return list<int>
             */
            #[\PHPVerify\Ensures('$result === $a')]
            function same(array $a): array { return $a; }
            PHP, ['same' => $verified]];
        yield 'a satisfied return declaration' => [<<<'PHP'
            /** @return non-empty-list<int> */
            #[\PHPVerify\Ensures('true')]
            function make(int $x): array { $a = [$x]; $a[] = 1; return $a; }
            PHP, ['make' => $verified]];
        yield 'a violated return declaration is disproved' => [<<<'PHP'
            /** @return list<int> */
            #[\PHPVerify\Ensures('true')]
            function make(int $x): array { return [1 => $x]; }
            PHP, ['make' => $disproved], 'Postcondition violated.'];
        yield 'a violated key declaration is disproved' => [<<<'PHP'
            /** @return array<string, int> */
            #[\PHPVerify\Ensures('true')]
            function make(int $x): array { if ($x > 0) { return ["a" => 1]; } return [$x]; }
            PHP, ['make' => $disproved]];
        yield 'a nullable return declaration admits null' => [<<<'PHP'
            /** @return ?non-empty-list<int> */
            #[\PHPVerify\Ensures('true')]
            function maybe(int $x): ?array { if ($x > 0) { return [$x]; } return null; }
            PHP, ['maybe' => $verified]];
        yield 'callers assume return declarations' => [<<<'PHP'
            /** @return non-empty-list<int> */
            #[\PHPVerify\Ensures('true')]
            function make(int $x): array { return [$x]; }
            #[\PHPVerify\Ensures('true')]
            function useIt(int $x): int { $a = make($x); return $a[0]; }
            PHP, ['make' => $verified, 'useIt' => $verified]];
        yield 'callers establish parameter declarations' => [<<<'PHP'
            /** @param non-empty-list<int> $a */
            #[\PHPVerify\Ensures('$result === $a[0]')]
            function head(array $a): int { return $a[0]; }
            #[\PHPVerify\Ensures('$result === 4')]
            function good(int $x): int { return head([4, 5]); }
            #[\PHPVerify\Ensures('true')]
            function bad(int $x): int { return head([]); }
            PHP, ['head' => $verified, 'good' => $verified, 'bad' => $unknown], 'Cannot establish callee precondition.'];
        yield 'nullable arrays in contracts' => [<<<'PHP'
            /** @param ?list<int> $a */
            #[\PHPVerify\Requires('$a === null || $a !== []')]
            #[\PHPVerify\Ensures('$result === ($a !== null)')]
            function present(?array $a): bool { return $a !== null; }
            PHP, ['present' => $verified]];
        yield 'counting in a postcondition through a loop' => [<<<'PHP'
            /**
             * @param list<int> $a
             * @return list<int>
             */
            #[\PHPVerify\Requires('\count($a) <= 1000')]
            #[\PHPVerify\Ensures('\count($result) === \count($a)')]
            function zeros(array $a): array {
                /** @var list<int> $out */
                $out = [];
                /** @invariant \count($out) === \PHPVerify\position() && \array_is_list($out) && \PHPVerify\nextKey($out) === \count($out) */
                foreach ($a as $v) { $out[] = 0; }
                return $out;
            }
            PHP, ['zeros' => $verified]];
        yield 'a list built in a loop needs its next key' => [<<<'PHP'
            /**
             * @param list<int> $a
             * @return list<int>
             */
            #[\PHPVerify\Requires('\count($a) <= 1000')]
            #[\PHPVerify\Ensures('true')]
            function zeros(array $a): array {
                /** @var list<int> $out */
                $out = [];
                /** @invariant \count($out) === \PHPVerify\position() && \array_is_list($out) */
                foreach ($a as $v) { $out[] = 0; }
                return $out;
            }
            PHP, ['zeros' => $unknown], 'Cannot establish loop invariant preservation.'];
        yield 'the next key of a list parameter may exceed its count' => [<<<'PHP'
            /** @param list<int> $a */
            #[\PHPVerify\Ensures('$result === (\PHPVerify\nextKey($a) === \count($a))')]
            function packed(array $a): bool { return true; }
            PHP, ['packed' => $disproved]];
        yield 'next keys of literals and after unset' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function keys(int $x): int { $a = [5 => 1, "k" => 2]; unset($a[5]); /** @invariant \PHPVerify\nextKey($a) === 6 && \PHPVerify\nextKey([]) === 0 && \PHPVerify\nextKey(["k" => 1]) === 0 && \PHPVerify\nextKey([-3 => 1]) === -2 @variant 0 */ while (false) { } return 1; }
            PHP, ['keys' => $verified]];
        yield 'next key of a non-array is unknown' => [<<<'PHP'
            #[\PHPVerify\Ensures('\PHPVerify\nextKey($x) === 0')]
            function keys(int $x): int { return 1; }
            PHP, ['keys' => $unknown], 'Unsupported argument of type Int to \PHPVerify\nextKey().'];
        yield 'next key in program code is unknown' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function keys(int $x): int { return \PHPVerify\nextKey([1]); }
            PHP, ['keys' => $unknown], 'Unsupported call to PHPVerify\nextKey()'];
        yield 'a declared variable type must accept the value' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function wrong(int $x): int { /** @var list<string> $out */ $out = [1]; return 1; }
            PHP, ['wrong' => $unknown], '$out of type array<Int> does not have the declared type array<String>.'];
        yield 'an unsupported declared variable type is unknown' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function wrong(int $x): int { /** @var list<float> $out */ $out = []; return 1; }
            PHP, ['wrong' => $unknown], 'Unsupported PHPDoc type: list<float>.'];
        yield 'an undeclared empty array keeps its type in a loop' => [<<<'PHP'
            /** @param list<int> $a */
            #[\PHPVerify\Ensures('true')]
            function zeros(array $a): int { $out = []; /** @invariant true */ foreach ($a as $v) { $out[] = 0; } return 1; }
            PHP, ['zeros' => $unknown], 'Unsupported loop: $out changes from array<never> to array<Int> in an iteration.'];
    }
}
