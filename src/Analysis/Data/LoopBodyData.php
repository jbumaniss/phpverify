<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

/**
 * States leaving one execution of a loop body, grouped by where control goes next.
 */
final readonly class LoopBodyData
{
    /**
     * @param list<SymbolicStateData> $continued States reaching the end of the body or a continue of this loop.
     * @param list<SymbolicStateData> $broken States reaching a break of this loop.
     */
    public function __construct(
        public array $continued,
        public array $broken,
    ) {}
}
