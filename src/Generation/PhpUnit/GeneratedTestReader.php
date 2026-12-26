<?php

declare(strict_types=1);

namespace PHPVerify\Generation\PhpUnit;

use PhpParser\Error;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * Lists the tests of a file written by {@see TestClassRenderer}.
 */
final readonly class GeneratedTestReader
{
    private Parser $parser;

    /**
     * @param Parser|null $parser PHP parser; null supports the newest syntax.
     * @param Standard $printer Prints the code of tests.
     */
    public function __construct(?Parser $parser = null, private Standard $printer = new Standard())
    {
        $this->parser = $parser ?? (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * Lists the tests: one for each data set, and one for each test method without any.
     *
     * @param string $content Content of a generated file.
     * @return array<string, string> Code of each test by its name, which starts with that of the test method.
     */
    public function tests(string $content): array
    {
        try {
            $nodes = $this->parser->parse($content) ?? [];
        } catch (Error) {
            return [];
        }
        $finder = new NodeFinder();
        $methods = [];
        foreach ($finder->findInstanceOf($nodes, ClassMethod::class) as $method) {
            $methods[$method->name->toString()] = $method;
        }
        $tests = [];
        foreach (array_filter($methods, static fn (string $name): bool => str_starts_with($name, 'test'), ARRAY_FILTER_USE_KEY) as $name => $method) {
            $code = $this->printer->prettyPrint([$method]);
            $provider = $methods['provide' . substr($name, strlen('test'))] ?? null;
            if ($provider === null) {
                $tests[$name] = $code;
            }
            foreach ($finder->findInstanceOf($provider->stmts ?? [], Yield_::class) as $set) {
                $printed = $this->printer->prettyPrintExpr($set);
                $tests["{$name} " . ($set->key === null ? $printed : $this->printer->prettyPrintExpr($set->key))] = "{$code}\n{$printed}";
            }
        }

        return $tests;
    }
}
