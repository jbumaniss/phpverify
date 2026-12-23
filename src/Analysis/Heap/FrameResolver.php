<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\FrameData;
use PHPVerify\Analysis\Data\FrameEntryData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Contract\Data\FrameTargetData;

/**
 * Resolves declared modification targets to object identities at the start of a function, so that later
 * assignments to the named variables cannot change what the function may modify.
 */
class FrameResolver
{
    /**
     * Resolves the targets of one function.
     *
     * @param list<FrameTargetData> $targets Declared targets.
     * @param array<string, ExpressionData> $variables Parameters, and `this` for instance methods, at entry.
     * @param string $fresh SMT term of the allocation counter at entry.
     * @return FrameData Resolved frame.
     * @throws UnsupportedException For targets that do not name an object parameter or one of its properties.
     */
    public function resolve(array $targets, array $variables, string $fresh): FrameData
    {
        return new FrameData(array_map(fn (FrameTargetData $target): FrameEntryData => $this->entry($target, $variables), $targets), $fresh);
    }

    /**
     * Resolves one target.
     *
     * @param FrameTargetData $target Declared target.
     * @param array<string, ExpressionData> $variables Values at entry.
     * @return FrameEntryData Resolved target.
     * @throws UnsupportedException When the target is not an object parameter or one of its declared properties.
     */
    protected function entry(FrameTargetData $target, array $variables): FrameEntryData
    {
        $value = $variables[$target->variable] ?? throw new UnsupportedException("Unsupported modification target {$target->describe()}: name a parameter or \$this.");
        $type = ObjectType::of($value->sort) ?? throw new UnsupportedException("Unsupported modification target {$target->describe()}: only objects can be modified.");
        $property = $target->property === null ? null : $type->model()->property($target->property);
        if ($target->property !== null && $property === null) {
            throw new UnsupportedException("Unsupported modification target {$target->describe()}: {$type->name()} declares no such property.");
        }

        return $value->sort instanceof NullableType
            ? new FrameEntryData($type, SmtBuilder::nonNull($value->term), SmtBuilder::not($value->sort->nullness($value->term)), $property)
            : new FrameEntryData($type, $value->term, SmtBuilder::true(), $property);
    }
}
