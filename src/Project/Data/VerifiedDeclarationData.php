<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

use PhpParser\Node\Stmt;
use PHPVerify\VerificationResult;

/**
 * An annotated declaration with its verification result.
 */
final readonly class VerifiedDeclarationData
{
    /**
     * @param Stmt\Function_|Stmt\ClassMethod $function Name-resolved declaration.
     * @param Stmt\ClassLike|null $class Class-like declaring a method; null for functions.
     * @param VerificationResult $result Verification outcome.
     * @param bool $nested Whether the declaration is inside another function and exists only once that has run.
     */
    public function __construct(
        public Stmt\Function_|Stmt\ClassMethod $function,
        public ?Stmt\ClassLike $class,
        public VerificationResult $result,
        public bool $nested = false,
    ) {}
}
