<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PHPVerify\VerificationResult;

/**
 * Declarations of one source and the results of those already verified, whose contracts calls may rely on.
 */
final class VerificationScope
{
    /** @var array<int, VerificationResult> */
    private array $results = [];

    /**
     * @param DeclarationRegistry $declarations Declarations calls are resolved against.
     */
    public function __construct(private readonly DeclarationRegistry $declarations) {}

    /**
     * Returns the declarations of the source.
     *
     * @return DeclarationRegistry Call resolution index.
     */
    public function declarations(): DeclarationRegistry
    {
        return $this->declarations;
    }

    /**
     * Returns the recorded result of a declaration.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration.
     * @return VerificationResult|null Result, or null when the declaration has not been verified yet.
     */
    public function result(Stmt\Function_|Stmt\ClassMethod $function): ?VerificationResult
    {
        return $this->results[spl_object_id($function)] ?? null;
    }

    /**
     * Records the result of a declaration's verification.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @param VerificationResult $result Its result.
     */
    public function record(Stmt\Function_|Stmt\ClassMethod $function, VerificationResult $result): void
    {
        $this->results[spl_object_id($function)] = $result;
    }
}
