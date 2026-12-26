<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;

/**
 * The object a verified constructor creates.
 */
final readonly class ConstructionData
{
    /**
     * @param ExpressionData $object Reference to the new object, bound to `$this`.
     * @param HeapData $heap Heap when the body starts: the object allocated with its defaults and promoted parameters.
     * @param string $fact Boolean SMT condition that the reference denotes a new object of the class.
     */
    public function __construct(
        public ExpressionData $object,
        public HeapData $heap,
        public string $fact,
    ) {}
}
