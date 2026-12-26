<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

/**
 * Implemented by frames of constructs a `break` or `continue` level counts: loops and switch statements.
 *
 * Each decides what the jumps that end at it do; a frame passes a jump with more levels on with one level less.
 */
interface JumpTargetInterface extends CompletionFrameInterface {}
