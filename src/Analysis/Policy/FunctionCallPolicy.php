<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Policy;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;

/**
 * Decides which function or static method a name-resolved call certainly invokes; override to trust other resolutions.
 */
class FunctionCallPolicy
{
    /**
     * Returns the global function a call invokes with plain positional arguments.
     *
     * Only a name resolved to a fully qualified global name is certain: an unqualified call in a
     * namespace, or an imported name, may invoke another function.
     *
     * @param FuncCall $call Name-resolved call node.
     * @return string|null Lower-case function name, or null when the callee or argument passing is uncertain.
     */
    public function globalFunction(FuncCall $call): ?string
    {
        $name = $call->name instanceof Name\FullyQualified ? $call->name->toLowerString() : null;

        return $name !== null && !str_contains($name, '\\') && $this->hasPlainArguments($call) ? $name : null;
    }

    /**
     * Returns the fully qualified name under which a declared function would certainly be invoked.
     *
     * A fully qualified name is certain. An unqualified name in a namespace invokes the namespaced function
     * whenever one of that name is declared, so its namespaced name is returned; the caller must confirm the
     * declaration, because otherwise PHP falls back to the global function.
     *
     * @param FuncCall $call Name-resolved call node.
     * @return string|null Lower-case fully qualified name without leading backslash, or null when uncertain.
     */
    public function declaredFunction(FuncCall $call): ?string
    {
        $namespaced = $call->name instanceof Name ? $call->name->getAttribute('namespacedName') : null;
        $name = match (true) {
            $call->name instanceof Name\FullyQualified => $call->name,
            $call->name instanceof Name && $call->name->isUnqualified() && $namespaced instanceof Name => $namespaced,
            default => null,
        };

        return $name !== null && $this->hasPlainArguments($call) ? $name->toLowerString() : null;
    }

    /**
     * Returns the class and method a static call certainly invokes with plain positional arguments.
     *
     * `self` denotes the class declaring the caller; `static` and `parent` are late or inherited bindings
     * and are uncertain.
     *
     * @param StaticCall $call Name-resolved static call node.
     * @param string|null $callerClass Lower-case fully qualified class declaring the caller, or null outside a class.
     * @return array{string, string}|null Lower-case class and method names, or null when uncertain.
     */
    public function staticMethod(StaticCall $call, ?string $callerClass): ?array
    {
        $class = match (true) {
            $call->class instanceof Name\FullyQualified => $call->class->toLowerString(),
            $call->class instanceof Name && $call->class->toLowerString() === 'self' => $callerClass,
            default => null,
        };

        return $class !== null && $call->name instanceof Identifier && $this->hasPlainArguments($call)
            ? [$class, $call->name->toLowerString()]
            : null;
    }

    /**
     * Tells whether the arguments of a method call or object creation bind to the parameters by position.
     *
     * @param CallLike $call Call node.
     * @return bool False when some argument is named, unpacked or passed by reference.
     */
    public function bindsByPosition(CallLike $call): bool
    {
        return $this->hasPlainArguments($call);
    }

    /**
     * Tells whether every argument is passed by value, positionally and without unpacking.
     *
     * @param CallLike $call Call node.
     * @return bool False for first-class callables and named, unpacked or by-reference arguments.
     */
    protected function hasPlainArguments(CallLike $call): bool
    {
        if ($call->isFirstClassCallable()) {
            return false;
        }

        foreach ($call->args as $arg) {
            if (!$arg instanceof Arg || $arg->unpack || $arg->byRef || $arg->name !== null) {
                return false;
            }
        }

        return true;
    }
}
