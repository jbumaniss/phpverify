<?php

declare(strict_types=1);

namespace PHPVerify;

use PHPVerify\Solver\Solver;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final readonly class SourceVerifier
{
    public function __construct(private Solver $solver) {}

    /** @return list<VerificationResult> */
    public function verify(string $source): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $nodes = $parser->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
        $verifier = new FunctionVerifier($parser, $this->solver);
        $results = [];

        foreach ((new NodeFinder())->find($nodes, static fn ($node) => $node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod) as $function) {
            if ($verifier->hasContract($function)) {
                $results[] = $verifier->verify($function);
            }
        }

        return $results;
    }
}
