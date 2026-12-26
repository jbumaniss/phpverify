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
     * @param bool $decided Whether a missing test means that there is none; false when the declaration or an object it needs was not verified, the solver was undecided or a limit was reached.
     */
    public function __construct(
        public VerifiedDeclarationData $declaration,
        public array $cases = [],
        public array $skipped = [],
        public array $notes = [],
        public bool $decided = true,
    ) {}
}
