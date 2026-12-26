<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Project\Data\VerifiedDeclarationData;

/**
 * Test cases of one declaration, independent of a test framework, and everything that did not become one.
 */
final readonly class TestPlanData
{
    /**
     * @param VerifiedDeclarationData $declaration Declaration under test.
     * @param list<TestCaseData> $cases Cases in a reproducible order.
     * @param list<SkippedInputData> $skipped Inputs without a reliable expectation.
     * @param list<string> $notes Why inputs or the whole declaration were not considered.
     */
    public function __construct(
        public VerifiedDeclarationData $declaration,
        public array $cases = [],
        public array $skipped = [],
        public array $notes = [],
    ) {}
}
