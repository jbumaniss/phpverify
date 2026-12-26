<?php

declare(strict_types=1);

namespace PHPVerify;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Project\DeclarationIndex;
use PHPVerify\Solver\Solver;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\VerificationScope;

/**
 * Verifies every annotated function and method of one PHP source string, or of several files using each other.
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

        return (new VerifiedFileData('', $this->declarationsOf($nodes, $this->verifyNodes($nodes))))->results()->results;
    }

    /**
     * Verifies all annotated declarations of several files, whose contracts may be used across files.
     *
     * Each file is parsed on its own. A file that cannot be parsed contributes no declarations, so whatever
     * depends on it is unknown; the other files are still verified.
     *
     * @param iterable<SourceFileData> $files Files of the project.
     * @return list<FileResultData> Results per file, in the given order.
     */
    public function verifyProject(iterable $files): array
    {
        return array_map(static fn (VerifiedFileData $file): FileResultData => $file->results(), $this->verifiedProject($files)->files);
    }

    /**
     * Verifies several files like {@see verifyProject()} and keeps their declarations, so that verified ones can be explored.
     *
     * @param iterable<SourceFileData> $files Files of the project.
     * @return VerifiedProjectData Declarations and results per file, in the given order.
     */
    public function verifiedProject(iterable $files): VerifiedProjectData
    {
        $parsed = [];
        $outcomes = [];
        foreach ($files as $file) {
            try {
                $parsed[] = $this->parse($file->source);
                $outcomes[] = [$file->path, array_key_last($parsed), null];
            } catch (Error $error) {
                $outcomes[] = [$file->path, null, $error->getMessage()];
            }
        }
        $scope = $this->verifyNodes((new DeclarationIndex($parsed))->nodes());

        return new VerifiedProjectData(array_map(
            fn (array $outcome): VerifiedFileData => new VerifiedFileData($outcome[0], $outcome[1] === null ? [] : $this->declarationsOf($parsed[$outcome[1]], $scope), $outcome[2]),
            $outcomes,
        ), $scope);
    }

    /**
     * Explores the symbolic paths of a verified declaration.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project.
     * @param VerifiedProjectData $project Verified project.
     * @return ExplorationData Paths of the declaration.
     * @throws UnsupportedException When the declaration is not verified or cannot be explored.
     */
    public function explore(VerifiedDeclarationData $declaration, VerifiedProjectData $project): ExplorationData
    {
        return $declaration->result->status === VerificationStatus::Verified
            ? $this->functions->explore($declaration->function, $project->scope)
            : throw new UnsupportedException("{$declaration->result->declaration()} is not verified.");
    }

    /**
     * Verifies the annotated declarations among nodes that may use each other's contracts.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @return VerificationScope Scope holding the settled results.
     */
    private function verifyNodes(array $nodes): VerificationScope
    {
        $scope = $this->functions->scope($nodes);
        $annotated = $this->annotated($nodes);
        $pending = $this->calleesFirst($annotated, $scope);
        while ($pending !== []) {
            foreach ($pending as $function) {
                $scope->record($function, $scope->verifying($function, fn (): VerificationResult => $this->functions->verify($function, $scope)));
            }
            $pending = $scope->unblocked();
        }
        $this->functions->settle($scope, $annotated);

        return $scope;
    }

    /**
     * Lists the annotated declarations among nodes with their results, naming the class of each method.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @param VerificationScope $scope Scope holding the results.
     * @return list<VerifiedDeclarationData> Declarations in source order.
     */
    private function declarationsOf(array $nodes, VerificationScope $scope): array
    {
        $finder = new NodeFinder();
        $classes = $nested = [];
        foreach ($finder->findInstanceOf($nodes, FunctionLike::class) as $outer) {
            foreach ($finder->findInstanceOf($outer->getStmts() ?? [], FunctionLike::class) as $inner) {
                $nested[spl_object_id($inner)] = true;
            }
        }
        foreach ($finder->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            foreach ($class->getMethods() as $method) {
                $classes[spl_object_id($method)] = $class;
            }
        }

        return array_map(
            static fn (Stmt\Function_|Stmt\ClassMethod $function): VerifiedDeclarationData => new VerifiedDeclarationData(
                $function,
                $classes[spl_object_id($function)] ?? null,
                ($scope->result($function) ?? throw new \LogicException('Declaration was not verified.'))
                    ->inClass(($classes[spl_object_id($function)] ?? null)?->namespacedName?->toString()),
                isset($nested[spl_object_id($function)]),
            ),
            $this->annotated($nodes),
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
     * The callees of a method call are approximated by name, so an order may place a caller too early; it is then
     * verified again once its callee is. On a real call cycle no callee is ever verified first, so recursive
     * calls give unknown.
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
     * Lists the functions and methods declaring contracts.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Distinct declarations in source order.
     */
    private function annotated(array $nodes): array
    {
        $declarations = (new NodeFinder())->find(
            $nodes,
            fn (Node $node): bool => ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod) && $this->functions->hasContract($node),
        );

        return array_values(array_column(array_map(static fn (Node $node): array => [spl_object_id($node), $node], $declarations), 1, 0));
    }
}
