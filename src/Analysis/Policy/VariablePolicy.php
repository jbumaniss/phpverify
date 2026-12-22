<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Policy;

/**
 * Decides which variable names are ordinary locals that the analysis may read and assign.
 */
class VariablePolicy
{
    /**
     * Lists names that are never ordinary locals.
     *
     * @return list<string> Variable names without the dollar sign.
     */
    public function nonLocal(): array
    {
        return ['this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];
    }

    /**
     * Tells whether a name denotes an ordinary local variable.
     *
     * @param string $name Variable name without the dollar sign.
     * @return bool True for ordinary locals.
     */
    public function isLocal(string $name): bool
    {
        return !in_array($name, $this->nonLocal(), true);
    }
}
