<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Declarations analysed together and the results of those already verified, whose contracts calls may rely on.
 */
final class VerificationScope
{
    /** @var array<int, VerificationResult> */
    private array $results = [];

    /** @var array<int, list<string>> */
    private array $reliance = [];

    /** @var array<int, array<int, Stmt\Function_|Stmt\ClassMethod>> */
    private array $dependencies = [];

    private Stmt\Function_|Stmt\ClassMethod|null $current = null;

    /** @var array<int, array{Stmt\Function_|Stmt\ClassMethod, array<int, true>}> */
    private array $blocked = [];

    /**
     * @param DeclarationRegistry $declarations Declarations calls are resolved against.
     * @param ClassRegistry $classes Classes whose objects the source's functions may use.
     */
    public function __construct(private readonly DeclarationRegistry $declarations, private readonly ClassRegistry $classes = new ClassRegistry([])) {}

    /**
     * Returns the classes of the source.
     *
     * @return ClassRegistry Class registry.
     */
    public function classes(): ClassRegistry
    {
        return $this->classes;
    }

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
        $result = $this->results[spl_object_id($function)] ?? null;
        if ($this->current !== null && $result?->status !== VerificationStatus::Verified) {
            $this->blocked[spl_object_id($this->current)][1][spl_object_id($function)] = true;
        }

        return $result;
    }

    /**
     * Runs the verification of one declaration, remembering which unverified results it asks for.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration being verified.
     * @param \Closure(): VerificationResult $verification Verification to run.
     * @return VerificationResult Its result.
     */
    public function verifying(Stmt\Function_|Stmt\ClassMethod $function, \Closure $verification): VerificationResult
    {
        $this->current = $function;
        $this->blocked[spl_object_id($function)] = [$function, []];
        unset($this->dependencies[spl_object_id($function)], $this->reliance[spl_object_id($function)]);
        try {
            return $verification();
        } finally {
            $this->current = null;
        }
    }

    /**
     * Lists the declarations that are unknown although a result their verification missed is verified by now.
     *
     * A verified declaration relies only on results verified before it, so verifying these again cannot make
     * declarations establish each other.
     *
     * @return list<Stmt\Function_|Stmt\ClassMethod> Declarations to verify again, in the order of their verification.
     */
    public function unblocked(): array
    {
        $unknown = array_filter($this->blocked, fn (array $entry, int $id): bool => ($this->results[$id] ?? null)?->status === VerificationStatus::Unknown
            && array_filter(array_keys($entry[1]), fn (int $missed): bool => ($this->results[$missed] ?? null)?->status === VerificationStatus::Verified) !== [], ARRAY_FILTER_USE_BOTH);

        return array_values(array_column($unknown, 0));
    }

    /**
     * Records the classes whose objects a declaration's verification assumed well-formed.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @param list<string> $classes Lower-case fully qualified class names.
     */
    public function rely(Stmt\Function_|Stmt\ClassMethod $function, array $classes): void
    {
        $this->reliance[spl_object_id($function)] = array_values(array_unique($classes));
    }

    /**
     * Lists the classes whose objects a declaration's verification assumed well-formed.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @return list<string> Lower-case fully qualified class names.
     */
    public function reliance(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        return $this->reliance[spl_object_id($function)] ?? [];
    }

    /**
     * Records that a declaration's verification relied on another declaration's verified contract.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration being verified.
     * @param Stmt\Function_|Stmt\ClassMethod $callee Declaration whose contract it used.
     */
    public function depend(Stmt\Function_|Stmt\ClassMethod $function, Stmt\Function_|Stmt\ClassMethod $callee): void
    {
        $this->dependencies[spl_object_id($function)][spl_object_id($callee)] = $callee;
    }

    /**
     * Lists the declarations whose verified contracts a declaration's verification used.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Callees, constructors and methods it relied on.
     */
    public function dependencies(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        return array_values($this->dependencies[spl_object_id($function)] ?? []);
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
