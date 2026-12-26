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
use PHPVerify\Verification\VerificationScope;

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
     * Verifies all annotated declarations in the source, each callee before its callers.
     *
     * @param string $source PHP source code.
     * @return list<VerificationResult> One result per annotated declaration, in source order.
     */
    public function verify(string $source): array
    {
        $nodes = $this->parse($source);
        $scope = $this->functions->scope($nodes);
        $annotated = array_values(array_filter($this->declarations($nodes), $this->functions->hasContract(...)));
        foreach ($this->calleesFirst($annotated, $scope) as $function) {
            $scope->record($function, $this->functions->verify($function, $scope));
        }
        $this->functions->settle($scope, $annotated);

        return array_map(
            static fn (Stmt\Function_|Stmt\ClassMethod $function): VerificationResult => $scope->result($function) ?? throw new \LogicException('Declaration was not verified.'),
            $annotated,
        );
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
     * Orders annotated declarations so that every annotated callee, and every constructor a declaration relies on, precedes its callers.
     *
     * Declarations on a call cycle keep an order in which some callee is still unverified when its caller
     * is verified, so recursive calls give unknown.
     *
     * @param list<Stmt\Function_|Stmt\ClassMethod> $annotated Annotated declarations in source order.
     * @param VerificationScope $scope Scope resolving calls.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Declarations in verification order.
     */
    protected function calleesFirst(array $annotated, VerificationScope $scope): array
    {
        $order = [];
        $visited = [];
        $visit = function (Stmt\Function_|Stmt\ClassMethod $function) use (&$visit, &$order, &$visited, $scope): void {
            if (isset($visited[spl_object_id($function)])) {
                return;
            }

            $visited[spl_object_id($function)] = true;
            $callees = [...$scope->declarations()->callees($function), ...$scope->classes()->constructorsUsedBy($function), ...$scope->classes()->methodsCalledBy($function)];
            foreach ($callees as $callee) {
                if ($this->functions->hasContract($callee)) {
                    $visit($callee);
                }
            }

            $order[] = $function;
        };
        array_map($visit, $annotated);

        return $order;
    }

    /**
     * Parses the source and resolves names.
     *
     * @param string $source PHP source code.
     * @return list<Node> Name-resolved top-level nodes.
     */
    private function parse(string $source): array
    {
        return array_values((new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($source) ?? []));
    }

    /**
     * Lists the functions and methods of the source.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Declarations in source order.
     */
    private function declarations(array $nodes): array
    {
        return (new NodeFinder())->find(
            $nodes,
            static fn (Node $node): bool => $node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod,
        );
    }
}
