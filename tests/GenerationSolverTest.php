<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\TestCase;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\GenerationSolver;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;

/**
 * Limits of generation, and how it asks about the state of objects.
 */
final class GenerationSolverTest extends TestCase
{
    public function testGenerationTimeIsLimitedForAllStepsTogether(): void
    {
        $now = 100.0;
        $solver = new GenerationSolver(self::answering(static fn (): SolverStatus => SolverStatus::Satisfiable), new GenerationLimitsPolicy(seconds: 5), static function () use (&$now): float { return $now; });
        $solver->begin();
        $now = 104.9;
        $solver->proceed();
        self::assertTrue($solver->isSatisfiable([], 'true'));
        self::assertTrue($solver->hasDecided());
        $now = 105.0;
        $solver->proceed();
        try {
            $solver->check([], 'true');
            self::fail('The limit was not enforced.');
        } catch (GenerationLimitException $exception) {
            self::assertSame('The limit of 5 seconds was reached.', $exception->getMessage());
        }
        self::assertFalse($solver->hasDecided());
        $solver->begin();
        self::assertTrue($solver->isSatisfiable([], 'true'));
    }

    public function testTheStateOfObjectsIsNoPartOfTheModel(): void
    {
        $asked = [];
        $solver = new GenerationSolver(self::answering(static function (array $variables, string $formula) use (&$asked): SolverStatus {
            $asked[] = [array_keys($variables), $formula];

            return SolverStatus::Satisfiable;
        }), new GenerationLimitsPolicy());

        self::assertTrue($solver->isSatisfiable(['v_x' => 'Int', 'v_heap.c1.n' => '(Array Int Int)'], '(= v_x (select v_heap.c1.n 1))'));
        self::assertSame([[['v_x'], '(exists ((v_heap.c1.n (Array Int Int))) (= v_x (select v_heap.c1.n 1)))']], $asked);
    }

    public function testAnUndecidedFormulaIsAskedInTheOtherForm(): void
    {
        $solver = new GenerationSolver(self::answering(static fn (array $variables, string $formula): SolverStatus => str_starts_with($formula, '(exists') || $variables === [] ? SolverStatus::Unknown : SolverStatus::Unsatisfiable), new GenerationLimitsPolicy());

        self::assertSame(SolverStatus::Unsatisfiable, $solver->check(['v_heap.c1.n' => '(Array Int Int)'], '(= 1 (select v_heap.c1.n 1))')->status);
        self::assertTrue($solver->hasDecided());
        self::assertSame(SolverStatus::Unknown, $solver->check([], 'true')->status);
        self::assertFalse($solver->hasDecided());
    }

    public function testAskingAgainCountsTowardsTheLimit(): void
    {
        $asked = 0;
        $solver = new GenerationSolver(self::answering(static function () use (&$asked): SolverStatus {
            ++$asked;

            return SolverStatus::Unknown;
        }), new GenerationLimitsPolicy());
        $solver->proceed(3);
        $solver->check(['v_heap.c1.n' => '(Array Int Int)'], 'true');
        $solver->check(['v_heap.c1.n' => '(Array Int Int)'], 'true');
        self::assertSame(3, $asked);

        $this->expectException(GenerationLimitException::class);
        $solver->check([], 'true');
    }

    public function testAnUndecidedFormulaIsNotAskedAgainOnceTheTimeIsOver(): void
    {
        $now = 0.0;
        $asked = 0;
        $solver = new GenerationSolver(self::answering(static function () use (&$now, &$asked): SolverStatus {
            ++$asked;
            $now += 5.0;

            return SolverStatus::Unknown;
        }), new GenerationLimitsPolicy(seconds: 5), static function () use (&$now): float { return $now; });

        self::assertSame(SolverStatus::Unknown, $solver->check(['v_heap.c1.n' => '(Array Int Int)'], 'true')->status);
        self::assertSame(1, $asked);
        self::assertFalse($solver->hasDecided());
    }

    /**
     * Creates a solver with given answers.
     *
     * @param \Closure(array<string, string>, string): SolverStatus $answer Answers a query.
     */
    private static function answering(\Closure $answer): Solver
    {
        return new readonly class($answer) implements Solver {
            public function __construct(private \Closure $answer) {}

            public function check(array $variables, string $formula): SolverResult
            {
                return new SolverResult(($this->answer)($variables, $formula));
            }
        };
    }
}
