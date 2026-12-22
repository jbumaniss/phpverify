<?php

declare(strict_types=1);

namespace PHPVerify;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPVerify\Solver\Solver;

/**
 * Verifies every annotated function and static method in a PHP source string.
 */
readonly class SourceVerifier
{
    private Parser $parser;
    private FunctionVerifier $functions;

    /**
     * @param Solver $solver Decides verification conditions.
     * @param Parser|null $parser Source parser; null uses the host PHP version.
     * @param FunctionVerifier|null $functions Function verifier; null uses the default with $parser and $solver.
     */
    public function __construct(Solver $solver, ?Parser $parser = null, ?FunctionVerifier $functions = null)
    {
        $this->parser = $parser ?? $this->defaultParser();
        $this->functions = $functions ?? new FunctionVerifier($this->parser, $solver);
    }

    /**
     * Verifies all annotated declarations in the source.
     *
     * @param string $source PHP source code.
     * @return list<VerificationResult> One result per annotated declaration, in source order.
     */
    public function verify(string $source): array
    {
        $annotated = array_filter($this->declarations($source), $this->functions->hasContract(...));

        return array_values(array_map($this->functions->verify(...), $annotated));
    }

    /**
     * Creates the parser used when none is injected.
     *
     * @return Parser Parser for the running PHP version.
     */
    protected function defaultParser(): Parser
    {
        return (new ParserFactory())->createForHostVersion();
    }

    /**
     * Parses the source and lists its functions and methods with resolved names.
     *
     * @param string $source PHP source code.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Declarations in source order.
     */
    private function declarations(string $source): array
    {
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($source) ?? []);

        return (new NodeFinder())->find(
            $nodes,
            static fn (Node $node): bool => $node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod,
        );
    }
}
