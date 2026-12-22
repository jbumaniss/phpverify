<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Policy;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;

/**
 * Decides which global function a call certainly invokes; override to trust other name resolutions.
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
        if ($name === null || str_contains($name, '\\')) {
            return null;
        }

        foreach ($call->args as $arg) {
            if (!$arg instanceof Arg || $arg->unpack || $arg->byRef || $arg->name !== null) {
                return null;
            }
        }

        return $name;
    }
}
