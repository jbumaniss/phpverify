<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Compiler\Rule\CallResultRule;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;

/**
 * Unconditionally declared functions and static methods of classes and enums of the name-resolved source, and the calls that certainly invoke them.
 *
 * Only top-level functions and the static methods of top-level classes are indexed; a name declared twice
 * is ambiguous and never resolved.
 */
class DeclarationRegistry
{
    /** @var array<string, Stmt\Function_|null> */
    private array $declaredFunctions = [];

    /** @var array<string, array<string, Stmt\ClassMethod|null>> */
    private array $methods = [];

    /** @var array<int, string> */
    private array $classOfMethod = [];

    /**
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     * @param FunctionCallPolicy $functions Policy deciding which name a call certainly invokes.
     */
    public function __construct(array $nodes, private readonly FunctionCallPolicy $functions)
    {
        foreach ($nodes as $node) {
            $this->index($node);
        }
    }

    /**
     * Returns the declaration a call certainly invokes, honouring method visibility.
     *
     * @param Expr $call Function or static method call.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Declaration containing the call.
     * @return Stmt\Function_|Stmt\ClassMethod|null Callee, or null when it is not certain or not declared in the source.
     */
    public function resolve(Expr $call, Stmt\Function_|Stmt\ClassMethod $caller): Stmt\Function_|Stmt\ClassMethod|null
    {
        if ($call instanceof Expr\FuncCall) {
            $name = $this->functions->declaredFunction($call);

            return $name === null ? null : $this->declaredFunctions[$name] ?? null;
        }

        $callerClass = $caller instanceof Stmt\ClassMethod ? $this->classOf($caller) : null;
        $target = $call instanceof Expr\StaticCall ? $this->functions->staticMethod($call, $callerClass) : null;
        $method = $target === null ? null : $this->methods[$target[0]][$target[1]] ?? null;

        return $method !== null && $this->accessible($method, $target[0], $caller) ? $method : null;
    }

    /**
     * Tells whether PHP lets a declaration call a method, constructors included: a public method from anywhere, a
     * private or protected one only from its own class, since supported classes are final and inherit nothing.
     *
     * @param Stmt\ClassMethod $method Called method.
     * @param string $class Lower-case fully qualified name of the class declaring the method.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Declaration containing the call.
     * @return bool True when the call is allowed.
     */
    public function accessible(Stmt\ClassMethod $method, string $class, Stmt\Function_|Stmt\ClassMethod $caller): bool
    {
        return VisibilityEnum::of($method)->admits($class, $caller instanceof Stmt\ClassMethod ? $this->classOf($caller) : null);
    }

    /**
     * Lists the declarations a function's body may call, for ordering verification callees first.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration to inspect.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Distinct resolvable callees, in order of first call.
     */
    public function callees(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $calls = (new NodeFinder())->find($function->stmts ?? [], static fn (Node $node): bool => $node instanceof Expr && CallResultRule::isCall($node));
        $callees = [];
        foreach ($calls as $call) {
            $callee = $call instanceof Expr ? $this->resolve($call, $function) : null;
            if ($callee !== null) {
                $callees[spl_object_id($callee)] = $callee;
            }
        }

        return array_values($callees);
    }

    /**
     * Returns the lower-case fully qualified name of the class declaring a method.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return string|null Class name, or null when the method is not declared in an indexed class.
     */
    public function classOf(Stmt\ClassMethod $method): ?string
    {
        return $this->classOfMethod[spl_object_id($method)] ?? null;
    }

    /**
     * Indexes one top-level node.
     *
     * @param Node $node Top-level node or namespace member.
     */
    private function index(Node $node): void
    {
        match (true) {
            $node instanceof Stmt\Namespace_ => array_map($this->index(...), $node->stmts),
            $node instanceof Stmt\Function_ && $node->namespacedName !== null => $this->addFunction($node->namespacedName->toLowerString(), $node),
            ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_) && $node->namespacedName !== null => $this->addClass($node->namespacedName->toLowerString(), $node),
            default => null,
        };
    }

    /**
     * Records a function, marking a repeated name as ambiguous.
     *
     * @param string $name Lower-case fully qualified name.
     * @param Stmt\Function_ $function Declaration.
     */
    private function addFunction(string $name, Stmt\Function_ $function): void
    {
        $this->declaredFunctions[$name] = array_key_exists($name, $this->declaredFunctions) ? null : $function;
    }

    /**
     * Records the methods of a class or enum; only static methods can be resolved, but every method knows its class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param Stmt\Class_|Stmt\Enum_ $declaration Class or enum declaration.
     */
    private function addClass(string $class, Stmt\Class_|Stmt\Enum_ $declaration): void
    {
        $ambiguous = array_key_exists($class, $this->methods);
        $this->methods[$class] ??= [];
        foreach ($declaration->getMethods() as $method) {
            $this->classOfMethod[spl_object_id($method)] = $class;
            $name = $method->name->toLowerString();
            $this->methods[$class][$name] = $ambiguous || !$method->isStatic() || array_key_exists($name, $this->methods[$class]) ? null : $method;
        }

        if ($ambiguous) {
            $this->methods[$class] = array_map(static fn (): null => null, $this->methods[$class]);
        }
    }
}
