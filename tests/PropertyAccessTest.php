<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Read and write visibility of properties: where a property may be written is decided separately from where it may be read.
 * Classes whose property accesses run hooks are unsupported.
 */
final class PropertyAccessTest extends TestCase
{
    /**
     * Version whose syntax declares asymmetric visibility.
     */
    private const string ASYMMETRIC_VERSION = '8.4';

    /**
     * @param string $expected Value PHP returns, or a part of the error it throws.
     */
    #[DataProvider('accesses')]
    #[DataProvider('asymmetricAccesses')]
    public function testAccesses(string $classes, string $returnType, string $body, bool $allowed, string $expected): void
    {
        $value = $allowed ? $expected : 1;
        $result = $this->resultOf("{$classes} #[\\PHPVerify\\Ensures('\$result === {$value}')] function access(): {$returnType} { {$body} }", 'access');

        self::assertSame($allowed ? VerificationStatus::Verified : VerificationStatus::Unknown, $result->status, $result->message);
        if (!$allowed) {
            self::assertStringContainsString('Unsupported write to', $result->message);
        }
    }

    #[DataProvider('accesses')]
    public function testAccessesAgreeWithPhp(string $classes, string $returnType, string $body, bool $allowed, string $expected): void
    {
        $this->assertPhpAgrees($classes, $returnType, $body, $allowed, $expected);
    }

    #[DataProvider('asymmetricAccesses')]
    #[RequiresPhp('>= 8.4.0')]
    public function testAsymmetricAccessesAgreeWithPhp(string $classes, string $returnType, string $body, bool $allowed, string $expected): void
    {
        $this->assertPhpAgrees($classes, $returnType, $body, $allowed, $expected);
    }

    /**
     * @return iterable<string, array{string, string, string, bool, string}>
     */
    public static function accesses(): iterable
    {
        $cell = 'final class Cell { public readonly int $value; %s }';
        $write = '$cell = new Cell(); $cell->value = 1; return $cell->value;';
        $scope = 'readonly property';
        $annotated = "#[\\PHPVerify\\Ensures('\$result === 1')]";

        yield 'readonly initialized outside its class' => [sprintf($cell, ''), 'int', $write, false, $scope];
        yield 'property of a readonly class initialized outside' => ['final readonly class Cell { public int $value; }', 'int', $write, false, $scope];
        yield 'readonly initialized in a static method of its class' => [sprintf($cell, "{$annotated} public static function make(): int { {$write} }"), 'int', 'return Cell::make();', true, '1'];
        yield 'readonly initialized by its constructor' => [sprintf($cell, "#[\\PHPVerify\\Ensures('\$this->value === \$v')] public function __construct(int \$v) { \$this->value = \$v; }"), 'int', '$cell = new Cell(4); return $cell->value;', true, '4'];
        yield 'readonly written again outside its class' => ["final class Cell { #[\\PHPVerify\\Ensures('\$this->value === \$value')] public function __construct(public readonly int \$value) {} }", 'int', '$cell = new Cell(1); $cell->value = 1; return $cell->value;', false, $scope];
        yield 'mutable property written outside' => ['final class Cell { public int $value = 0; }', 'int', $write, true, '1'];
        yield 'mutable state reached through a readonly reference' => ["final class Cell { public int \$value = 0; } final class Holder { #[\\PHPVerify\\Ensures('\$this->cell === \$cell')] public function __construct(public readonly Cell \$cell) {} }", 'int', '$holder = new Holder(new Cell()); $holder->cell->value = 7; return $holder->cell->value;', true, '7'];
    }

    /**
     * @return iterable<string, array{string, string, string, bool, string}>
     */
    public static function asymmetricAccesses(): iterable
    {
        $cell = 'final class Cell { %s int $value = 0; %s }';
        $write = '$cell = new Cell(); $cell->value = 1; return $cell->value;';
        $method = "#[\\PHPVerify\\Ensures('\$result === 1')] public static function make(): int { {$write} }";

        yield 'private(set) written outside' => [sprintf($cell, 'public private(set)', ''), 'int', $write, false, 'private(set) property'];
        yield 'private(set) without a read visibility written outside' => [sprintf($cell, 'private(set)', ''), 'int', $write, false, 'private(set) property'];
        yield 'protected(set) written outside' => [sprintf($cell, 'public protected(set)', ''), 'int', $write, false, 'protected(set) property'];
        yield 'public(set) written outside' => [sprintf($cell, 'public public(set)', ''), 'int', $write, true, '1'];
        yield 'private(set) written inside' => [sprintf($cell, 'public private(set)', $method), 'int', 'return Cell::make();', true, '1'];
        yield 'protected(set) written inside' => [sprintf($cell, 'public protected(set)', $method), 'int', 'return Cell::make();', true, '1'];
        yield 'private(set) read outside' => [sprintf($cell, 'public private(set)', ''), 'int', '$cell = new Cell(); return $cell->value;', true, '0'];
        yield 'promoted private(set) written outside' => ["final class Cell { #[\\PHPVerify\\Ensures('\$this->value === \$value')] public function __construct(public private(set) int \$value) {} }", 'int', '$cell = new Cell(3); $cell->value = 1; return $cell->value;', false, 'private(set) property'];
        yield 'public(set) readonly initialized outside' => ['final class Cell { public public(set) readonly int $value; }', 'int', $write, true, '1'];
        yield 'private(set) readonly initialized outside' => ['final class Cell { public private(set) readonly int $value; }', 'int', $write, false, 'private(set) property'];
        yield 'mutable state reached through a private(set) reference' => ["final class Cell { public int \$value = 0; } final class Holder { #[\\PHPVerify\\Ensures('\$this->cell === \$cell')] public function __construct(public private(set) Cell \$cell) {} }", 'int', '$holder = new Holder(new Cell()); $holder->cell->value = 7; return $holder->cell->value;', true, '7'];
    }

    public function testWritesFromAnotherClassAreRejected(): void
    {
        $source = "final class Cell { public readonly int \$value; } final class Other { #[\\PHPVerify\\Ensures('\$result === 1')] public static function fill(): int { \$cell = new Cell(); \$cell->value = 1; return \$cell->value; } }";
        $result = $this->resultOf($source, 'fill');

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString('Unsupported write to protected(set) readonly property Cell::$value', $result->message);
    }

    public function testSetVisibilityWiderThanReadVisibilityIsUnsupported(): void
    {
        $source = "final class Cell { private public(set) int \$value = 0; #[\\PHPVerify\\Ensures('\$result === 1')] public static function make(): int { \$cell = new Cell(); \$cell->value = 1; return \$cell->value; } }";
        $result = $this->resultOf($source, 'make');

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString('must not be weaker than its set visibility', $result->message);
    }

    #[DataProvider('declarations')]
    public function testDeclaredSetVisibilityIsPreserved(string $declaration, VisibilityEnum $read, VisibilityEnum $write, bool $externallyMutable): void
    {
        $nodes = (new NodeTraverser(new NameResolver()))
            ->traverse($this->parser()->parse("<?php final class Cell { {$declaration} }") ?? []);
        $property = $this->modelOf($nodes);

        self::assertSame([$read, $write, $externallyMutable], [$property->visibility, $property->setVisibility, $property->externallyMutable]);
    }

    /**
     * @return iterable<string, array{string, VisibilityEnum, VisibilityEnum, bool}>
     */
    public static function declarations(): iterable
    {
        [$public, $protected, $private] = [VisibilityEnum::Public, VisibilityEnum::Protected, VisibilityEnum::Private];

        yield 'public' => ['public int $value;', $public, $public, true];
        yield 'protected' => ['protected int $value;', $protected, $protected, false];
        yield 'private' => ['private int $value;', $private, $private, false];
        yield 'public readonly' => ['public readonly int $value;', $public, $protected, false];
        yield 'private readonly' => ['private readonly int $value;', $private, $private, false];
        yield 'public(set)' => ['public public(set) int $value;', $public, $public, true];
        yield 'protected(set)' => ['public protected(set) int $value;', $public, $protected, false];
        yield 'private(set)' => ['public private(set) int $value;', $public, $private, false];
        yield 'protected private(set)' => ['protected private(set) int $value;', $protected, $private, false];
        yield 'public(set) readonly' => ['public public(set) readonly int $value;', $public, $public, false];
        yield 'promoted private(set)' => ['public function __construct(public private(set) int $value) {}', $public, $private, false];
        yield 'promoted readonly' => ['public function __construct(public readonly int $value) {}', $public, $protected, false];
    }

    /**
     * Each class breaks, through a hook, a contract that would hold if its property were plain storage.
     *
     * @param string $function Declaration whose contract the hook breaks.
     * @param string $plain Value `access()` would return without the hook.
     * @param string $hooked Value PHP returns.
     */
    #[DataProvider('hookedClasses')]
    public function testClassesWithPropertyHooksAreUnsupported(string $classes, string $function, string $body, string $plain, string $hooked): void
    {
        $result = $this->resultOf("{$classes} #[\\PHPVerify\\Ensures('\$result === {$plain}')] function access(): int { {$body} }", $function);

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString('Unsupported class type Cell: property hooks are not supported', $result->message, "PHP returns {$hooked}.");
    }

    #[DataProvider('hookedClasses')]
    #[RequiresPhp('>= 8.4.0')]
    public function testPropertyHooksChangeBehaviourInPhp(string $classes, string $function, string $body, string $plain, string $hooked): void
    {
        self::assertNotSame($plain, $hooked, "The hook must break the contract of {$function}.");
        $this->assertPhpAgrees($classes, 'int', $body, true, $hooked);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function hookedClasses(): iterable
    {
        $promoted = "final class Cell { #[\\PHPVerify\\Ensures('\$this->value === \$value')] public function __construct(%s) {} %s }";
        $read = '$cell = new Cell(3); return $cell->value;';
        $get = 'public int $value { get => $this->value + 1; }';
        $set = 'private int $value { set => $value * 2; }';

        yield 'caller reading a promoted property with a get hook' => [sprintf($promoted, $get, ''), 'access', $read, '3', '4'];
        yield 'caller reading a promoted property with a set hook' => [sprintf($promoted, 'public int $value { set => $value * 2; }', ''), 'access', $read, '3', '6'];
        yield 'caller reading a promoted property with a set hook body' => [sprintf($promoted, 'public int $value { set(int $new) { $this->value = 0; } }', ''), 'access', $read, '3', '0'];
        yield 'caller reading a promoted property with both hooks' => [sprintf($promoted, 'public int $value { get => $this->value + 1; set => $value * 2; }', ''), 'access', $read, '3', '7'];
        yield 'caller reading a property promoted by its hook alone' => [sprintf($promoted, 'int $value { get => $this->value + 1; }', ''), 'access', $read, '3', '4'];
        yield 'caller reading a hooked property with a set visibility' => [sprintf($promoted, 'public private(set) int $value { get => $this->value + 1; }', ''), 'access', $read, '3', '4'];
        yield 'constructor named in upper case' => [str_replace('__construct', '__CONSTRUCT', sprintf($promoted, $get, '')), 'access', $read, '3', '4'];
        yield 'constructor promoting a hooked property' => [sprintf($promoted, $get, ''), '__construct', $read, '3', '4'];
        yield 'method writing a hooked property' => [sprintf($promoted, $set, "#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('\$result === 3')] public function store(): int { \$this->value = 3; return \$this->value; }"), 'store', '$cell = new Cell(1); return $cell->store();', '3', '6'];
        yield 'static factory reading a hooked property' => [sprintf($promoted, $get, "#[\\PHPVerify\\Ensures('\$result === 3')] public static function make(): int { \$cell = new Cell(3); return \$cell->value; }"), 'make', 'return Cell::make();', '3', '4'];
        yield 'function receiving a hooked object' => [sprintf($promoted, "public readonly int \$plain, {$get}", '') . " #[\\PHPVerify\\Ensures('\$result === \$cell->plain')] function read(Cell \$cell): int { return \$cell->plain; }", 'read', '$cell = new Cell(3, 3); return $cell->value;', '3', '4'];
        yield 'ordinary property with a get hook' => ['final class Cell { public int $value = 3 { get => $this->value + 1; } }', 'access', '$cell = new Cell(); return $cell->value;', '3', '4'];
        yield 'ordinary property with a set hook' => ['final class Cell { public int $value = 0 { set => $value * 2; } }', 'access', '$cell = new Cell(); $cell->value = 3; return $cell->value;', '3', '6'];
    }

    public function testPromotedPropertiesWithoutHooksStaySupported(): void
    {
        $source = "final class Cell { #[\\PHPVerify\\Ensures('\$this->value === \$value')] public function __construct(public int \$value, private readonly int \$other) {} } #[\\PHPVerify\\Ensures('\$result === 3')] function access(): int { \$cell = new Cell(3, 4); return \$cell->value; }";

        foreach (['__construct', 'access'] as $function) {
            $result = $this->resultOf($source, $function);
            self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
        }
    }

    /**
     * Both access decisions can be overridden independently.
     */
    public function testAccessDecisionsCanBeReplacedIndependently(): void
    {
        $readOnly = new class extends ExpressionCompiler {
            public function allowsWrite(PropertyModelData $property): bool
            {
                return false;
            }
        };
        $source = "final class Cell { public int \$value = 5; } #[\\PHPVerify\\Ensures('\$result === 5')] function read(): int { \$cell = new Cell(); return \$cell->value; } #[\\PHPVerify\\Ensures('\$result === 1')] function write(): int { \$cell = new Cell(); \$cell->value = 1; return \$cell->value; }";
        $functions = new FunctionVerifier($this->parser(), $this->solver(), engine: new ExecutionEngine($readOnly));

        self::assertSame(VerificationStatus::Verified, $this->resultOf($source, 'read', $functions)->status);
        self::assertSame(VerificationStatus::Verified, $this->resultOf($source, 'write')->status);
        self::assertStringContainsString('Unsupported write to public(set) property Cell::$value', $this->resultOf($source, 'write', $functions)->message);
    }

    private function assertPhpAgrees(string $classes, string $returnType, string $body, bool $allowed, string $expected): void
    {
        $namespace = 'PHPVerifyAccessRun' . bin2hex(random_bytes(4));
        $source = preg_replace("/#\\[\\\\PHPVerify[^\\]]*\\]/", '', $classes) ?? self::fail('No classes.');
        eval("namespace {$namespace}; {$source} function access(): {$returnType} { {$body} }");
        if ($allowed) {
            self::assertSame($expected, var_export(("\\{$namespace}\\access")(), true));

            return;
        }

        $this->expectException(\Error::class);
        $this->expectExceptionMessage($expected);
        ("\\{$namespace}\\access")();
    }

    /**
     * @param list<\PhpParser\Node> $nodes Name-resolved nodes declaring `Cell`.
     */
    private function modelOf(array $nodes): PropertyModelData
    {
        return (new ClassRegistry($nodes))->model('cell')->property('value') ?? self::fail('No property.');
    }

    private function parser(): Parser
    {
        return (new ParserFactory())->createForVersion(PhpVersion::fromString(self::ASYMMETRIC_VERSION));
    }

    private function solver(): Z3Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }

    private function resultOf(string $source, string $function, ?FunctionVerifier $functions = null): VerificationResult
    {
        $results = (new SourceVerifier($this->solver(), $this->parser(), $functions))->verify("<?php {$source}");
        $matching = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }
}
