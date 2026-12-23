<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Heap\ClassTrustInterface;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\Contract\ContractReader;
use PHPVerify\VerificationStatus;

/**
 * Trusts the classes of one source whose objects only verified code can make ill-formed.
 *
 * A class is trusted when its constructor is verified, or when it has none and every property has a default
 * without a refinement, and no other method of the class may write properties.
 */
class ScopeClassTrust implements ClassTrustInterface
{
    /**
     * @param VerificationScope $scope Source declarations and recorded results.
     * @param ContractReader $contracts Reader telling which methods declare contracts.
     * @param PropertyWriteScanner $writes Scanner finding methods that may write properties.
     */
    public function __construct(
        private readonly VerificationScope $scope,
        private readonly ContractReader $contracts,
        private readonly PropertyWriteScanner $writes = new PropertyWriteScanner(),
    ) {}

    /** @inheritDoc */
    public function trusts(ClassModelData $class): bool
    {
        return $this->distrust($class) === null;
    }

    /**
     * Explains why objects of a class may not be assumed well-formed.
     *
     * @param ClassModelData $class Class of the objects.
     * @return string|null Reason, or null when the class is trusted.
     */
    public function distrust(ClassModelData $class): ?string
    {
        $constructor = $class->method('__construct');
        $writers = array_filter($class->methods, fn ($method): bool => $method !== $constructor && $this->writes->writes($method));
        $result = $constructor === null ? null : $this->scope->result($constructor);
        $defaulted = array_filter($class->properties, static fn (PropertyModelData $property): bool => $property->default !== null && $property->refinements === []);

        return match (true) {
            $writers !== [] => 'method ' . array_values($writers)[0]->name->toString() . ' may write properties',
            $constructor === null => count($defaulted) === count($class->properties) ? null : 'it has no constructor initializing every property',
            !$this->contracts->hasContract($constructor) => 'its constructor has no contract',
            $result === null => 'its constructor is recursive or not yet verified',
            $result->status !== VerificationStatus::Verified => "its constructor is {$result->status->value}",
            default => null,
        };
    }
}
