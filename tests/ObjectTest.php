<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Object references, identity, aliasing and reads of object state from the heap.
 */
final class ObjectTest extends TestCase
{
    private const string POINT = <<<'PHP'
        final class Point
        {
            public int $x = 0;
            private int $secret = 0;
            public readonly int $y;
        }
        PHP;

    #[DataProvider('cases')]
    public function testObjects(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf(self::POINT . "\n" . $source, $function);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;

        yield 'returning a parameter returns the same object' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $p')]
            function same(Point $p): Point { return $p; }
            PHP, 'same', $verified];

        yield 'assignment copies the reference, not the object' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === ($a === $b)')]
            function alias(Point $a, Point $b): bool { $c = $a; return $c === $b; }
            PHP, 'alias', $verified];

        yield 'parameters may alias' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === false')]
            function distinct(Point $a, Point $b): bool { return $a === $b; }
            PHP, 'distinct', $disproved];

        yield 'parameters may be distinct' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === true')]
            function aliased(Point $a, Point $b): bool { return $a === $b; }
            PHP, 'aliased', $disproved];

        yield 'nullable reference falls back' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $p || ($p === null && $result === $d)')]
            function orDefault(?Point $p, Point $d): Point { return $p ?? $d; }
            PHP, 'orDefault', $verified];

        yield 'nullable reference is null or an object' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === ($p !== null)')]
            function present(?Point $p): bool { return $p !== null; }
            PHP, 'present', $verified];

        yield 'objects are not used as conditions' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function truthy(Point $p): int { if ($p) { return 1; } return 2; }
            PHP, 'truthy', $unknown, 'Expected Bool, got Point.'];

        yield 'read in an unreachable branch is not checked' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function unreachable(Point $p): int { if ($p !== $p) { return $p->x; } return 1; }
            PHP, 'unreachable', $verified];

        yield 'loop may replace a reference' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result === $a || $result === $b')]
            function pick(Point $a, Point $b, int $n): Point
            {
                $c = $a;
                /** @invariant ($c === $a || $c === $b) && 0 <= $i && $i <= $n @variant $n - $i */
                for ($i = 0; $i < $n; $i++) { $c = $b; }
                return $c;
            }
            PHP, 'pick', $verified];

        yield 'loop does not invent objects' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result === $a')]
            function keep(Point $a, Point $b, int $n): Point
            {
                $c = $a;
                /** @invariant ($c === $a || $c === $b) && 0 <= $i && $i <= $n @variant $n - $i */
                for ($i = 0; $i < $n; $i++) { $c = $b; }
                return $c;
            }
            PHP, 'keep', $unknown, 'Postconditions do not follow from the loop invariants.'];

        yield 'public mutable property of a supplied object is not assumed initialized' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function readX(Point $p): int { return $p->x; }
            PHP, 'readX', $unknown, 'Cannot establish operation safety.'];

        yield 'readonly property of a supplied object is not assumed initialized before constructors are verified' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function readY(Point $p): int { return $p->y; }
            PHP, 'readY', $unknown, 'Cannot establish operation safety.'];

        yield 'read through a null reference is unsafe' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function readNullable(?Point $p): int { return $p->x; }
            PHP, 'readNullable', $unknown, 'Cannot establish operation safety.'];

        yield 'contract read of a property that may be uninitialized is undefined' => [<<<'PHP'
            #[\PHPVerify\Ensures('$p->x === $p->x')]
            function inContract(Point $p): int { return 1; }
            PHP, 'inContract', $unknown, 'Cannot establish contract well-definedness.'];

        yield 'precondition read of a property that may be uninitialized is undefined' => [<<<'PHP'
            #[\PHPVerify\Requires('$p->x > 0')]
            #[\PHPVerify\Ensures('true')]
            function inPrecondition(Point $p): int { return 1; }
            PHP, 'inPrecondition', $unknown, 'Cannot establish contract well-definedness.'];

        yield 'private property is not accessible outside its class' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function readSecret(Point $p): int { return $p->secret; }
            PHP, 'readSecret', $unknown, 'Unsupported access to private property Point::$secret.'];

        yield 'private property is not accessible from another class' => [<<<'PHP'
            final class Reader
            {
                #[\PHPVerify\Ensures('true')]
                public static function peek(Point $p): int { return $p->secret; }
            }
            PHP, 'peek', $unknown, 'Unsupported access to private property Point::$secret.'];

        yield 'undeclared property is unsupported' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function readMissing(Point $p): int { return $p->missing; }
            PHP, 'readMissing', $unknown, 'Unsupported access to undeclared property Point::$missing.'];

        yield 'objects of different classes are not compared' => [<<<'PHP'
            final class Other {}
            #[\PHPVerify\Ensures('$result === false')]
            function mixed(Point $p, Other $o): bool { return $p === $o; }
            PHP, 'mixed', $unknown];

        yield 'objects are not converted to strings' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function text(Point $p): string { return 'p' . $p; }
            PHP, 'text', $unknown, 'Unsupported conversion of Point to string.'];

        yield 'loose comparison of objects is unsupported' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function loose(Point $a, Point $b): bool { return $a == $b; }
            PHP, 'loose', $unknown];

        yield 'property writes are not modelled yet' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function write(Point $p): int { $p->x = 1; return 1; }
            PHP, 'write', $unknown];

        yield 'unsetting a property is unsupported' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function remove(Point $p): int { unset($p->x); return 1; }
            PHP, 'remove', $unknown];

        yield 'presence test of a property is unsupported' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function present(Point $p): bool { return isset($p->x); }
            PHP, 'present', $unknown, 'Unsupported operand of a presence test'];

        yield 'coalescing a property still requires it to be initialized' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function fallback(Point $p): int { return $p->x ?? 0; }
            PHP, 'fallback', $unknown, 'Cannot establish operation safety.'];

        yield 'calls passing objects are not modelled yet' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $p')]
            function identity(Point $p): Point { return $p; }
            #[\PHPVerify\Ensures('$result === $p')]
            function caller(Point $p): Point { return identity($p); }
            PHP, 'caller', $unknown, 'calls passing or returning objects are not supported'];
    }

    #[DataProvider('unsupportedClasses')]
    public function testUnsupportedClassTypes(string $classes, string $type, string $message): void
    {
        $function = "#[\\PHPVerify\\Ensures('true')]\nfunction subject({$type} \$o): int { return 1; }";
        $result = $this->resultOf(str_contains($classes, 'namespace') ? "{$classes} namespace { {$function} }" : "{$classes}\n{$function}", 'subject');

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function unsupportedClasses(): iterable
    {
        yield 'non-final class' => ['class Open {}', 'Open', 'only final classes are supported'];
        yield 'abstract class' => ['abstract class Base {}', 'Base', 'only final classes are supported'];
        yield 'class extending another' => ['class Base {} final class Child extends Base {}', 'Child', 'class inheritance is not supported'];
        yield 'interface' => ['interface Shape {}', 'Shape', 'only final classes declared in the analysed source are supported'];
        yield 'undeclared class' => ['', 'Missing', 'only final classes declared in the analysed source are supported'];
        yield 'class declared twice' => ['namespace A { final class Twice {} } namespace A { final class Twice {} }', '\A\Twice', 'declared more than once'];
        yield 'trait use' => ['trait T {} final class WithTrait { use T; }', 'WithTrait', 'traits are not supported'];
        yield 'magic getter' => ['final class Magic { public function __get(string $n): int { return 1; } }', 'Magic', 'magic method __get is not supported'];
        yield 'destructor' => ['final class Finalizer { public function __destruct() {} }', 'Finalizer', 'magic method __destruct is not supported'];
        yield 'untyped property' => ['final class Loose { public $x; }', 'Loose', 'Unsupported untyped property Loose::$x.'];
        yield 'self type' => ['final class Me { public static function m(self $o): int { return 1; } }', 'self', 'relative class name self is not supported'];
    }

    public function testStaticMethodMayAccessPrivatePropertyOfItsClass(): void
    {
        $result = $this->resultOf(<<<'PHP'
            final class Counter
            {
                private int $count = 0;

                #[\PHPVerify\Ensures('true')]
                public static function read(Counter $c): int { return $c->count; }
            }
            PHP, 'read');

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Cannot establish operation safety.', $result->message);
    }

    public function testClassRegistryOverrideRejectsFurtherFeatures(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $functions = new readonly class ($parser, $solver) extends FunctionVerifier {
            protected function classes(array $nodes): ClassRegistry
            {
                return new class ($nodes) extends ClassRegistry {
                    protected function unsupportedDeclaration(Stmt\Class_ $declaration): ?string
                    {
                        return $declaration->isReadonly() ? 'readonly classes are rejected by policy' : parent::unsupportedDeclaration($declaration);
                    }
                };
            }
        };
        $source = "<?php readonly final class Frozen {}\n#[\\PHPVerify\\Ensures('\$result === \$f')]\nfunction keep(Frozen \$f): Frozen { return \$f; }";

        $default = (new SourceVerifier($solver, $parser))->verify($source)[0];
        $custom = (new SourceVerifier($solver, $parser, $functions))->verify($source)[0];

        self::assertSame(VerificationStatus::Verified, $default->status, $default->message);
        self::assertSame(VerificationStatus::Unknown, $custom->status);
        self::assertStringContainsString('readonly classes are rejected by policy', $custom->message);
    }

    public function testSignatureReaderSubclassSurvivesClassResolution(): void
    {
        $reader = new class extends SignatureReader {};

        self::assertInstanceOf($reader::class, $reader->withClasses(new ClassRegistry([])));
    }

    public function testSourcesWithoutClassesKeepTheirSolverConstants(): void
    {
        $result = $this->resultOf("#[\\PHPVerify\\Ensures('\$result === 1')]\nfunction f(int \$x): int { return \$x; }", 'f');

        self::assertSame(VerificationStatus::Disproved, $result->status);
        self::assertStringNotContainsString('heap', (string) $result->counterexample);
    }

    /**
     * Runs each identity function in PHP on aliased, distinct and null references: a verified postcondition must hold
     * on every run, and a disproved one must fail on some run.
     */
    #[DataProvider('identityFunctions')]
    public function testIdentityAgreesWithPhp(string $body, string $returnType, string $ensures, VerificationStatus $expected): void
    {
        $source = "final class Point { public int \$x = 0; }\n"
            . "#[\\PHPVerify\\Ensures('" . addslashes($ensures) . "')]\n"
            . "function subject(Point \$a, ?Point \$b): {$returnType} { {$body} }";
        $verified = $this->resultOf($source, 'subject');
        $runs = $this->runInPhp($body, $ensures);

        self::assertSame($expected, $verified->status, $verified->message);
        if ($expected === VerificationStatus::Verified) {
            self::assertNotContains(false, $runs);
        } else {
            self::assertContains(false, $runs);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, VerificationStatus}>
     */
    public static function identityFunctions(): iterable
    {
        yield 'identity of aliases' => ['$c = $a; return $c === $b;', 'bool', '$result === ($a === $b)', VerificationStatus::Verified];
        yield 'aliases are not assumed distinct' => ['return $a === $b;', 'bool', '$result === false', VerificationStatus::Disproved];
        yield 'null is not an object' => ['if ($b === null) { return $a; } return $b;', '?Point', '$result !== null', VerificationStatus::Verified];
        yield 'fallback may differ from the first object' => ['return $b ?? $a;', 'Point', '$result === $a', VerificationStatus::Disproved];
    }

    /**
     * @param string $body Function body.
     * @param string $ensures Postcondition.
     * @return list<bool> Whether the postcondition held, per run.
     */
    private function runInPhp(string $body, string $ensures): array
    {
        // The bodies and postconditions are fixed test data; a fresh namespace keeps each run's class distinct.
        $namespace = 'PHPVerifyObjectRun' . bin2hex(random_bytes(4));
        eval("namespace {$namespace}; final class Point { public int \$x = 0; }"
            . "function subject(Point \$a, ?Point \$b): mixed { {$body} }"
            . "function holds(Point \$a, ?Point \$b, mixed \$result): bool { return {$ensures}; }");
        $point = "\\{$namespace}\\Point";
        $first = new $point();
        $runs = [];
        foreach ([[$first, $first], [$first, new $point()], [$first, null]] as [$a, $b]) {
            $runs[] = ("\\{$namespace}\\holds")($a, $b, ("\\{$namespace}\\subject")($a, $b));
        }

        return $runs;
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
        foreach ($results as $result) {
            if ($result->name === $function) {
                return $result;
            }
        }

        self::fail("No result for {$function}.");
    }
}
