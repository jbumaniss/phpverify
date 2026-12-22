<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;

final class FunctionCallPolicyTest extends TestCase
{
    #[DataProvider('calls')]
    public function testResolvesOnlyCertainGlobalCalls(string $source, ?string $expected): void
    {
        self::assertSame($expected, (new FunctionCallPolicy())->globalFunction($this->call($source)));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function calls(): iterable
    {
        yield 'global file' => ['intdiv($a, $b);', 'intdiv'];
        yield 'fully qualified in a namespace' => ['namespace App; \intdiv($a, $b);', 'intdiv'];
        yield 'case-insensitive name' => ['\INTDIV($a, $b);', 'intdiv'];
        yield 'unqualified in a namespace' => ['namespace App; intdiv($a, $b);', null];
        yield 'imported function' => ['namespace App; use function Other\intdiv; intdiv($a, $b);', null];
        yield 'namespaced function' => ['\Other\intdiv($a, $b);', null];
        yield 'named arguments' => ['\intdiv(num1: $a, num2: $b);', null];
        yield 'unpacked arguments' => ['\intdiv(...$a);', null];
        yield 'dynamic callee' => ['$f($a, $b);', null];
    }

    #[DataProvider('declaredCalls')]
    public function testDeclaredFunctionNames(string $source, ?string $expected): void
    {
        self::assertSame($expected, (new FunctionCallPolicy())->declaredFunction($this->call($source)));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function declaredCalls(): iterable
    {
        yield 'global file' => ['helper($a);', 'helper'];
        yield 'unqualified in a namespace' => ['namespace App; Helper($a);', 'app\helper'];
        yield 'qualified in a namespace' => ['namespace App; Sub\helper($a);', 'app\sub\helper'];
        yield 'imported function' => ['namespace App; use function Other\helper; helper($a);', 'other\helper'];
        yield 'fully qualified' => ['namespace App; \Other\helper($a);', 'other\helper'];
        yield 'named arguments' => ['helper(value: $a);', null];
        yield 'unpacked arguments' => ['helper(...$a);', null];
        yield 'first-class callable' => ['helper(...);', null];
        yield 'dynamic callee' => ['$f($a);', null];
    }

    #[DataProvider('staticCalls')]
    public function testStaticMethodNames(string $source, ?string $callerClass, ?array $expected): void
    {
        $statements = (new ParserFactory())->createForHostVersion()->parse("<?php {$source}") ?? [];
        $call = (new NodeFinder())->findFirstInstanceOf((new NodeTraverser(new NameResolver()))->traverse($statements), StaticCall::class);
        self::assertInstanceOf(StaticCall::class, $call);

        self::assertSame($expected, (new FunctionCallPolicy())->staticMethod($call, $callerClass));
    }

    /**
     * @return iterable<string, array{string, string|null, array{string, string}|null}>
     */
    public static function staticCalls(): iterable
    {
        yield 'class name' => ['namespace App; Stock::Take($a);', null, ['app\stock', 'take']];
        yield 'imported class' => ['namespace App; use Other\Stock; Stock::take($a);', null, ['other\stock', 'take']];
        yield 'self in a class' => ['self::take($a);', 'app\stock', ['app\stock', 'take']];
        yield 'self outside a class' => ['self::take($a);', null, null];
        yield 'late static binding' => ['static::take($a);', 'app\stock', null];
        yield 'parent' => ['parent::take($a);', 'app\stock', null];
        yield 'dynamic method' => ['Stock::$method($a);', null, null];
        yield 'named arguments' => ['Stock::take(value: $a);', null, null];
    }

    /**
     * Parses and name-resolves a snippet like SourceVerifier, returning its first call.
     *
     * @param string $source PHP statements without the opening tag.
     * @return FuncCall First function call.
     */
    private function call(string $source): FuncCall
    {
        $statements = (new ParserFactory())->createForHostVersion()->parse("<?php {$source}") ?? [];
        $traverser = new NodeTraverser(new NameResolver());
        /** @var list<Stmt> $resolved */
        $resolved = $traverser->traverse($statements);
        $call = (new NodeFinder())->findFirstInstanceOf($resolved, FuncCall::class);

        return $call instanceof FuncCall ? $call : self::fail('No call in snippet.');
    }
}
