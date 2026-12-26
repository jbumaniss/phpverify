<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Verifies declarations with default parameter values and calls omitting their arguments.
 */
final class DefaultParameterTest extends TestCase
{
    /** Verified declarations whose parameters have defaults; each contract determines the result. */
    private const string LIBRARY = <<<'PHP'
        use PHPVerify\{Requires, Ensures, Modifies};

        final class Price
        {
            #[Requires('$amount >= 0 && $discount >= 0 && $discount <= $amount')]
            #[Ensures('$this->amount === $amount && $this->discount === $discount')]
            public function __construct(public readonly int $amount = 100, public readonly int $discount = 2 * 5) {}

            #[Requires('$this->amount >= 0 && $this->amount < 1000000 && $quantity > 0 && $quantity < 1000 && $fee > -1000 && $fee < 1000')]
            #[Ensures('$result === $this->amount - $quantity + $fee')]
            public function total(int $quantity = 1, int $fee = -5): int { return $this->amount - $quantity + $fee; }

            #[Ensures('$result->amount === 7 && $result->discount === $discount')]
            #[Requires('$discount >= 0 && $discount <= 7')]
            public static function cheap(int $discount = 0): Price { return new Price(7, $discount); }
        }

        final class Stock
        {
            #[Requires('$left >= 0')]
            #[Ensures('$this->left === $left')]
            public function __construct(private int $left) {}

            #[Ensures('$result === $this->left')]
            public function left(): int { return $this->left; }

            #[Requires('$units > 0 && $units <= $this->left')]
            #[Modifies('$this->left')]
            #[Ensures('$this->left === \PHPVerify\old($this->left) - $units')]
            public function take(int $units = 1): void { $this->left = $this->left - $units; }
        }

        #[Ensures('$result === $a * 100 + $b * 10 + $c')]
        #[Requires('$a >= 0 && $a < 10 && $b >= 0 && $b < 10 && $c >= 0 && $c < 10')]
        function digits(int $a, int $b = 2, int $c = 1 + 2): int { return $a * 100 + $b * 10 + $c; }

        #[Ensures('($label === null && $result === "none") || ($label !== null && $result === $label)')]
        function label(?string $label = null): string { return $label ?? 'none'; }

        #[Ensures('$result === $text . $suffix')]
        function decorate(string $text = "a" . 'b', string $suffix = '!'): string { return $text . $suffix; }

        #[Ensures('$result === ($on ? 1 : 0)')]
        function flag(bool $on = !false): int { return $on ? 1 : 0; }

        #[Ensures('($price === null && $result === 0) || ($price !== null && $result === $price->amount)')]
        function amountOf(?Price $price = null): int { return $price === null ? 0 : $price->amount; }

        /** @param list<int> $values */
        #[Ensures('$result === \count($values)')]
        function size(array $values = [4, 5]): int { return \count($values); }

        #[Ensures('$result === $x')]
        function lowest(int $x = -9223372036854775807 - 1): int { return $x; }
        PHP;

    #[DataProvider('calls')]
    public function testOmittedArgumentsAgreeWithPhp(string $body): void
    {
        $namespace = 'Defaults' . hash('xxh32', $body);
        $library = "namespace {$namespace};\n" . self::LIBRARY;
        $actual = eval("{$library}\nreturn (static function () { {$body} })();");
        $type = get_debug_type($actual);
        $caller = static fn (string $name, mixed $result): string => "\n#[Ensures('\$result === " . addcslashes(var_export($result, true), "'\\") . "')]\nfunction {$name}(): {$type} { {$body} }";
        $statuses = $this->statuses("<?php {$library}{$caller('agreeing', $actual)}{$caller('differing', is_int($actual) ? $actual ^ 1 : "{$actual}?")}");
        $differing = array_pop($statuses);

        self::assertSame(array_fill_keys(array_keys($statuses), VerificationStatus::Verified), $statuses);
        self::assertNotSame(VerificationStatus::Verified, $differing);
    }

    /** @return iterable<string, array{string}> */
    public static function calls(): iterable
    {
        yield 'all but the required one omitted' => ['return digits(1);'];
        yield 'last omitted' => ['return digits(1, 7);'];
        yield 'none omitted' => ['return digits(1, 7, 9);'];
        yield 'nullable default' => ['return label();'];
        yield 'nullable default replaced' => ["return label('x');"];
        yield 'string expressions' => ['return decorate();'];
        yield 'first string given' => ["return decorate('z');"];
        yield 'negated boolean' => ['return flag();'];
        yield 'boolean given' => ['return flag(false);'];
        yield 'promoted constructor parameters' => ['$price = new Price(); return $price->amount * 1000 + $price->discount;'];
        yield 'one promoted parameter given' => ['$price = new Price(50); return $price->amount * 1000 + $price->discount;'];
        yield 'method with negative default' => ['$price = new Price(30); return $price->total();'];
        yield 'method with one argument' => ['$price = new Price(30); return $price->total(2);'];
        yield 'static method' => ['$price = Price::cheap(); return $price->amount * 10 + $price->discount;'];
        yield 'default object null' => ['return amountOf();'];
        yield 'default object given' => ['return amountOf(new Price(8, 0));'];
        yield 'state change by the default' => ['$stock = new Stock(5); $stock->take(); $stock->take(2); $stock->take(); return $stock->left();'];
        yield 'array default' => ['return size();'];
        yield 'array given' => ['return size([1]);'];
        yield 'smallest integer' => ['return lowest() + 1;'];
        yield 'evaluated once per call' => ['return digits(digits(0, 0), digits(0, 0) + 1);'];
    }

    #[DataProvider('unknownDeclarations')]
    public function testUnsupportedDefaultIsUnknown(string $parameters, string $message): void
    {
        $results = $this->verify("<?php use PHPVerify\\Ensures;\n#[Ensures('\$result === 1')]\nfunction f({$parameters}): int { return 1; }\n#[Ensures('\$result === 1')]\nfunction given(): int { return f(1); }");

        self::assertSame([VerificationStatus::Unknown, VerificationStatus::Unknown], array_column($results, 'status'));
        self::assertStringContainsString($message, $results[0]->message);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unknownDeclarations(): iterable
    {
        yield 'overflow' => ['int $x = 9223372036854775807 + 1', 'not known to evaluate'];
        yield 'overflow by one below' => ['int $x = -9223372036854775807 - 2', 'not known to evaluate'];
        yield 'division by zero' => ['int $x = 1 % 0', 'not known to evaluate'];
        yield 'implicitly nullable' => ['int $x = null', 'declare the type nullable'];
        yield 'implicitly nullable, other case' => ['int $x = \NULL', 'declare the type nullable'];
        yield 'null by expression' => ['int $x = null ?? null', 'Expected Int'];
        yield 'wrong type' => ["int \$x = '1'", 'Expected Int'];
        yield 'constant' => ['int $x = PHP_INT_SIZE', 'Expr_ConstFetch'];
        yield 'class constant' => ['int $x = Foo::BAR', 'Expr_ClassConstFetch'];
        yield 'float' => ['int $x = 1.0', 'Scalar_Float'];
        yield 'call' => ['int $x = \abs(1)', 'call in a constant expression'];
        yield 'object' => ['int $x = 1, ?Foo $y = new Foo()', ''];
        yield 'unused by the call, after a given one' => ['int $x, int $y = PHP_INT_SIZE', 'Expr_ConstFetch'];
        yield 'by reference' => ['int &$x = 1', 'Unsupported parameter declaration.'];
        yield 'variadic' => ['int ...$x', 'Unsupported parameter declaration.'];
    }

    #[DataProvider('rejectedCalls')]
    public function testCallNotBoundByDefaultsIsNotVerified(string $call, VerificationStatus $status, string $message): void
    {
        $results = $this->verify('<?php ' . self::LIBRARY . <<<PHP

            #[Requires('\$x > 0')]
            #[Ensures('\$result === \$x')]
            function positive(int \$x = 0): int { return \$x; }
            #[Ensures('\$result === \$a')]
            function early(int \$a = 1, int \$b): int { return \$a; }
            #[Ensures('true')]
            function caller(): int { return {$call}; }
            PHP);
        $result = array_pop($results);

        self::assertSame($status, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /** @return iterable<string, array{string, VerificationStatus, string}> */
    public static function rejectedCalls(): iterable
    {
        yield 'required argument omitted' => ['digits()', VerificationStatus::Unknown, 'digits() must pass 1 to 3 arguments.'];
        yield 'too many' => ['digits(1, 2, 3, 4)', VerificationStatus::Unknown, 'digits() must pass 1 to 3 arguments.'];
        yield 'too many for one optional' => ['flag(true, true)', VerificationStatus::Unknown, 'flag() must pass 0 to 1 argument.'];
        yield 'default before a required parameter is no default' => ['early()', VerificationStatus::Unknown, 'early() must pass exactly 2 arguments.'];
        yield 'default before a required parameter, one given' => ['early(1)', VerificationStatus::Unknown, 'early() must pass exactly 2 arguments.'];
        yield 'default violating the precondition' => ['positive()', VerificationStatus::Unknown, 'Cannot establish callee precondition.'];
        yield 'named' => ['digits(a: 1)', VerificationStatus::Unknown, 'digits()'];
        yield 'unpacked' => ['digits(...[1])', VerificationStatus::Unknown, ''];
    }

    public function testDefaultIsOnlyAnInitialValueForTheDeclaration(): void
    {
        $results = $this->verify("<?php #[PHPVerify\\Ensures('\$result === 5')]\nfunction f(int \$x = 5): int { return \$x; }");

        self::assertSame(VerificationStatus::Disproved, $results[0]->status, 'Callers may pass another value.');
    }

    public function testDefaultMayNotViolateItsDocumentedType(): void
    {
        $results = $this->verify(<<<'PHP'
            <?php
            use PHPVerify\Ensures;
            /** @param list<int> $x */
            #[Ensures('$result === 1')]
            function f(array $x = [1 => 5]): int { return 1; }
            #[Ensures('true')]
            function caller(): int { return f(); }
            PHP);

        self::assertSame(VerificationStatus::Verified, $results[0]->status);
        self::assertSame([VerificationStatus::Unknown, 'Cannot establish callee precondition. '], [$results[1]->status, $results[1]->message]);
    }

    /** @param list<VerificationStatus> $expected */
    #[DataProvider('interfaces')]
    public function testOptionalInterfaceParameters(string $interface, string $implementation, array $expected): void
    {
        $results = $this->verify(<<<PHP
            <?php
            use PHPVerify\\{Requires, Ensures};
            interface Rate {
                #[Ensures('\$result >= 0')]
                public function of(int {$interface}): int;
            }
            final class Flat implements Rate {
                #[Ensures('\$result === 3')]
                public function of(int {$implementation}): int { return 3; }
            }
            PHP);

        self::assertSame($expected, array_column($results, 'status'));
    }

    /** @return iterable<string, array{string, string, list<VerificationStatus>}> */
    public static function interfaces(): iterable
    {
        yield 'optional in both, other value' => ['$x = 1', '$y = 2', [VerificationStatus::Unknown, VerificationStatus::Verified]];
        yield 'optional in the implementation only' => ['$x', '$x = 2', [VerificationStatus::Unknown, VerificationStatus::Verified]];
        yield 'required by the implementation' => ['$x = 1', '$x', [VerificationStatus::Unknown, VerificationStatus::Unknown]];
    }

    public function testDefaultsAcrossFiles(): void
    {
        $files = [
            new SourceFileData('caller.php', "<?php\nnamespace App;\nuse PHPVerify\\Ensures;\nuse Shop\\Price;\n#[Ensures('\$result === 100')]\nfunction usual(): int { return (new Price())->amount; }"),
            new SourceFileData('price.php', "<?php\nnamespace Shop;\n" . self::LIBRARY),
        ];
        $results = (new SourceVerifier($this->solver()))->verifyProject($files);

        self::assertSame(VerificationStatus::Verified, $results[0]->results[0]->status, $results[0]->results[0]->message);
    }

    #[DataProvider('propertyDefaults')]
    public function testPropertyDefaultsUseProgramArithmetic(string $default, VerificationStatus $status): void
    {
        $results = $this->verify("<?php final class Box { public int \$x = {$default}; }\n#[PHPVerify\\Ensures('true')]\nfunction f(): int { \$box = new Box(); return \$box->x; }");

        self::assertSame($status, $results[0]->status, $results[0]->message);
    }

    /** @return iterable<string, array{string, VerificationStatus}> */
    public static function propertyDefaults(): iterable
    {
        yield 'largest integer' => ['9223372036854775806 + 1', VerificationStatus::Verified];
        yield 'overflow' => ['9223372036854775807 + 1', VerificationStatus::Unknown];
    }

    private function solver(): Z3Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }

    /** @return list<\PHPVerify\VerificationResult> */
    private function verify(string $source): array
    {
        return (new SourceVerifier($this->solver()))->verify($source);
    }

    /** @return array<string, VerificationStatus> */
    private function statuses(string $source): array
    {
        $statuses = [];
        foreach ($this->verify($source) as $result) {
            $statuses[$result->class === null ? basename(strtr($result->name, '\\', '/')) : $result->declaration()] = $result->status;
        }

        return $statuses;
    }
}
