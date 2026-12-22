<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Expr\FuncCall;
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
