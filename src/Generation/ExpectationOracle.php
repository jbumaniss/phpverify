<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Expectation\ExpectationInterface;
use PHPVerify\Generation\Expectation\ReturnExpectation;
use PHPVerify\Generation\Expectation\ThrowExpectation;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ReturnPathData;
use PHPVerify\Verification\Data\ThrowPathData;

/**
 * Establishes what a verified function does for concrete arguments, by proof over all its paths.
 *
 * The function is never executed. A result is expected only when the contract and every feasible path give that
 * result, and an exception only when every feasible path throws one of the same declared class.
 */
final readonly class ExpectationOracle
{
    /** Classes that also match a failure to call the function at all. */
    private const array INDISTINCT = ['throwable', 'error'];

    /**
     * @param ValueEstablisher $values Establishes values within the limits.
     */
    public function __construct(private ValueEstablisher $values) {}

    /**
     * Establishes an expectation.
     *
     * @param ExplorationData $exploration Explored function, which must be verified.
     * @param InputData $input Concrete arguments.
     * @return ExpectationInterface Established outcome.
     * @throws UnestablishedException When none is certain; the message is the reason.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function expect(ExplorationData $exploration, InputData $input): ExpectationInterface
    {
        try {
            $called = SmtBuilder::and($exploration->precondition, $input->matches($exploration));
        } catch (UnsupportedException $exception) {
            throw new UnestablishedException($exception->getMessage(), previous: $exception);
        }
        $returns = SmtBuilder::and($called, self::anyPath($exploration->returns));
        $canReturn = $exploration->returns !== [] && $this->values->isPossible($exploration->symbols, $returns);
        $throwing = array_values(array_filter(
            $exploration->throws,
            fn (ThrowPathData $path): bool => $this->values->isPossible($exploration->symbols, SmtBuilder::and($called, $path->point->path)),
        ));

        return match (true) {
            $canReturn && $throwing !== [] => throw new UnestablishedException('the call may return or throw'),
            $canReturn => $this->result($exploration, $called),
            $throwing !== [] => $this->exception($throwing),
            default => throw new UnestablishedException('no outcome is feasible'),
        };
    }

    /**
     * Establishes the returned value.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $called Condition of the call.
     * @return ReturnExpectation Expected result.
     * @throws UnestablishedException When it is not certain.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function result(ExplorationData $exploration, string $called): ReturnExpectation
    {
        $result = $exploration->result ?? throw new UnestablishedException('nothing is returned to compare');
        $outcomes = array_map(static fn (ReturnPathData $return): string => SmtBuilder::and($return->point->path, SmtBuilder::or(
            $return->admitted ?? SmtBuilder::true(),
            self::isReturned($return, $result),
        )), $exploration->returns);

        return new ReturnExpectation($this->values->establish($exploration->symbols, SmtBuilder::and($called, SmtBuilder::or(...$outcomes)), $result));
    }

    /**
     * Establishes the class of the exception.
     *
     * @param list<ThrowPathData> $throwing Feasible paths.
     * @return ThrowExpectation Expected exception.
     * @throws UnestablishedException When it is not certain or too general to be told from a failing call.
     */
    private function exception(array $throwing): ThrowExpectation
    {
        $classes = array_values(array_unique(array_map(static fn (ThrowPathData $path): ?string => $path->declared, $throwing)));

        return match (true) {
            count($classes) > 1 => throw new UnestablishedException('exceptions of several declared classes are possible'),
            $classes[0] === null => throw new UnestablishedException('the class of the exception is not declared'),
            in_array(strtolower($classes[0]), self::INDISTINCT, true) => throw new UnestablishedException("the declared class {$classes[0]} also covers errors of the test itself"),
            default => new ThrowExpectation($classes[0]),
        };
    }

    /**
     * Builds the condition that a path returns a result.
     *
     * @param ReturnPathData $return Path.
     * @param ExpressionData $result Result.
     * @return string Boolean SMT term.
     */
    private static function isReturned(ReturnPathData $return, ExpressionData $result): string
    {
        return $result->sort->identical($result->term, $return->point->value->convertTo($result->sort)->term);
    }

    /**
     * Builds the condition that one of the paths is followed.
     *
     * @param list<ReturnPathData> $paths Paths.
     * @return string Boolean SMT term.
     */
    private static function anyPath(array $paths): string
    {
        return SmtBuilder::or(...array_map(static fn (ReturnPathData $path): string => $path->point->path, $paths));
    }
}
