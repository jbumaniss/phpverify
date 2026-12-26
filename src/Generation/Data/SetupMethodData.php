<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PhpParser\Node\Stmt;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * A verified method that may bring an object into another state.
 */
final readonly class SetupMethodData
{
    /**
     * @param Stmt\ClassMethod $method Declaration.
     * @param ExplorationData $exploration Its paths.
     * @param MaterialData $material Literals and objects for its arguments.
     */
    public function __construct(public Stmt\ClassMethod $method, public ExplorationData $exploration, public MaterialData $material) {}
}
