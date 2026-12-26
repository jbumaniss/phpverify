<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

use PhpParser\Node\Stmt;
use PHPVerify\Verification\VerificationScope;

/**
 * A verified project: its declarations, and the scope in which verified contracts may be relied on.
 */
final readonly class VerifiedProjectData
{
    /**
     * @param list<VerifiedFileData> $files Files in the given order.
     * @param VerificationScope $scope Scope holding the settled results.
     */
    public function __construct(public array $files, public VerificationScope $scope) {}

    /**
     * Finds the verification result of a declaration.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration.
     * @return VerifiedDeclarationData|null Declaration with its result, or null when it has no contract.
     */
    public function declaration(Stmt\Function_|Stmt\ClassMethod $function): ?VerifiedDeclarationData
    {
        foreach ($this->files as $file) {
            foreach ($file->declarations as $declaration) {
                if ($declaration->function === $function) {
                    return $declaration;
                }
            }
        }

        return null;
    }
}
