<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Generation\PhpUnit\Data\GeneratedFileData;
use PHPVerify\Generation\PhpUnit\TestClassRenderer;
use PHPVerify\Generation\TestPlanner;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Runner\Data\DeclarationPlanData;
use PHPVerify\Runner\Data\GenerationReportData;
use PHPVerify\Runner\Data\GenerationRequestData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Data\TestFileReportData;
use PHPVerify\Runner\Data\TestLocationData;
use PHPVerify\Runner\Enum\ReportFormat;
use PHPVerify\Runner\Enum\TestFileStateEnum;
use PHPVerify\Runner\Exception\ConfigurationException;
use PHPVerify\Runner\Output\ReportOutputInterface;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use Throwable;

/**
 * Verifies sources and keeps the tests generated from them up to date; every entry point uses it.
 */
final readonly class GenerationRunner
{
    /** Seconds the solver has for each query of generation, whose number is large and whose answers are optional. */
    private const int SOLVER_TIMEOUT = 2;

    private VerificationRunner $verification;

    private TestPlanner $planner;

    /**
     * @param SourceVerifier|null $verifier Source verifier; null uses the Z3 executable named by `PHPVERIFY_Z3`, or `z3`.
     * @param TestPlanner|null $planner Plans tests with the same verifier; null uses the default limits and candidates.
     * @param ConfigurationLoader $configurations Reads the configuration.
     * @param SourceFinder $sources Finds the source files.
     * @param TestClassRenderer $renderer Renders test classes.
     * @param TestFileStore $store Keeps test files.
     */
    public function __construct(
        ?SourceVerifier $verifier = null,
        ?TestPlanner $planner = null,
        private ConfigurationLoader $configurations = new ConfigurationLoader(),
        SourceFinder $sources = new SourceFinder(),
        private TestClassRenderer $renderer = new TestClassRenderer(),
        private TestFileStore $store = new TestFileStore(),
    ) {
        $binary = getenv('PHPVERIFY_Z3') ?: 'z3';
        $verifier ??= new SourceVerifier(new Z3Solver($binary));
        $this->verification = new VerificationRunner($verifier, $configurations, $sources);
        $this->planner = $planner ?? TestPlanner::create($verifier, new Z3Solver($binary, self::SOLVER_TIMEOUT));
    }

    /**
     * Generates or checks tests and writes the report in the requested format.
     *
     * @param GenerationRequestData $request Options of the run.
     * @param ReportOutputInterface $output Receives the report.
     * @return int Exit code: 0 all files as generated, 1 some are not or a check could not confirm it, 2 incomplete.
     */
    public function run(GenerationRequestData $request, ReportOutputInterface $output): int
    {
        $format = ReportFormat::tryFrom($request->run->format);
        $report = $format === null
            ? new GenerationReportData([], [], [ReportFormat::unknown($request->run->format)])
            : $this->generate($request);
        ($format ?? ReportFormat::Text)->generationReporter()->report($report, $output);

        return $report->exitCode();
    }

    /**
     * Generates or checks tests.
     *
     * Nothing is written when any selected source could not be analysed, since tests depending on it would be lost.
     *
     * @param GenerationRequestData $request Options of the run; its format is not used.
     * @return GenerationReportData Report.
     */
    public function generate(GenerationRequestData $request): GenerationReportData
    {
        try {
            $location = $this->configurations->load($request->run)->tests
                ?? throw new ConfigurationException('No place for generated tests: set "tests" with a "path" and a "namespace" in ' . ConfigurationLoader::DEFAULT_FILE . '.');
        } catch (ConfigurationException $exception) {
            return new GenerationReportData([], [], [new ProblemData($exception->getMessage())]);
        }
        if ($request->check && $request->overwrite !== []) {
            return new GenerationReportData([], [], [new ProblemData('A check writes nothing, so --overwrite cannot be used with --check.')]);
        }
        $run = $this->verification->project($request->run);
        if ($run->project === null) {
            return new GenerationReportData([], [], $run->problems);
        }
        $paths = new PathResolver($request->run->workingDirectory);
        try {
            $declarations = $this->plans($run->project, $paths);
        } catch (Throwable $exception) {
            return new GenerationReportData([], [], [...$run->problems, new ProblemData("Generation failed: {$exception->getMessage()}")]);
        }
        [$files, $collisions] = $this->render($declarations, $location, $paths);
        try {
            $others = $this->others($files, $declarations, $run->project, $location, $paths);
        } catch (\UnexpectedValueException) {
            return new GenerationReportData($declarations, [], [...$run->problems, ...$collisions, new ProblemData('Cannot search for obsolete test files.', $location->path)]);
        }
        $approved = array_map($paths->absolute(...), $request->overwrite);
        $unused = array_map(static fn (string $path): ProblemData => new ProblemData('No tests are generated for this file, so it is not overwritten.', $path), array_values(array_diff($approved, array_keys($files))));
        $problems = [...$run->problems, ...$collisions, ...$unused];
        $write = !$request->check && $problems === [];
        $reports = [];
        foreach ($files as $path => $file) {
            try {
                $state = $write
                    ? $this->store->store($path, $file, in_array($path, $approved, true))
                    : $this->store->state($path, $file);
                $reports[] = new TestFileReportData($paths->relative($path), $state, $file->tests);
            } catch (\RuntimeException $exception) {
                $problems[] = new ProblemData($exception->getMessage(), $paths->relative($path));
            }
        }

        return new GenerationReportData($declarations, [...$reports, ...$others], $problems, $request->check);
    }

    /**
     * Plans the tests of all declarations.
     *
     * @param VerifiedProjectData $project Verified project.
     * @param PathResolver $paths Paths of the run.
     * @return list<DeclarationPlanData> Plans in source order.
     */
    private function plans(VerifiedProjectData $project, PathResolver $paths): array
    {
        $plans = [];
        foreach ($project->files as $file) {
            foreach ($file->declarations as $declaration) {
                $plans[] = new DeclarationPlanData($paths->relative($file->path), $this->planner->plan($declaration, $project));
            }
        }

        return $plans;
    }

    /**
     * Renders one file for each class and function with tests.
     *
     * @param list<DeclarationPlanData> $declarations Plans.
     * @param TestLocationData $location Place of the tests.
     * @param PathResolver $paths Paths of the run.
     * @return array{array<string, GeneratedFileData>, list<ProblemData>} Files by absolute path, and names used twice.
     */
    private function render(array $declarations, TestLocationData $location, PathResolver $paths): array
    {
        $groups = $files = $problems = $taken = [];
        foreach ($declarations as $declaration) {
            $node = $declaration->plan->declaration;
            $groups[$declaration->path . "\0" . ($node->class === null ? $node->result->declaration() . '()' : $node->result->class)][] = $declaration;
        }
        foreach ($groups as $group) {
            $file = $this->renderer->render(array_map(static fn (DeclarationPlanData $declaration) => $declaration->plan, $group), $location->namespace, $group[0]->path);
            if ($file === null) {
                continue;
            }
            $path = $paths->absolute("{$location->path}/{$file->path}");
            if (isset($taken[strtolower($path)])) {
                $problems[] = new ProblemData("{$group[0]->plan->declaration->result->declaration()} needs the same test file as another declaration: {$paths->relative($path)}.", $group[0]->path);
                continue;
            }
            $taken[strtolower($path)] = true;
            $files[$path] = $file;
        }

        return [$files, $problems];
    }

    /**
     * Finds generated files the analysed sources give no tests for: obsolete ones, and those of declarations whose
     * outcomes were not established this time.
     *
     * Files generated from existing sources outside this run are left alone, since nothing is known about them.
     *
     * @param array<string, GeneratedFileData> $files Current files by absolute path.
     * @param list<DeclarationPlanData> $declarations Plans.
     * @param VerifiedProjectData $project Verified project.
     * @param TestLocationData $location Place of the tests.
     * @param PathResolver $paths Paths of the run.
     * @return list<TestFileReportData> Obsolete and retained files.
     * @throws \UnexpectedValueException When a directory of the tests cannot be read.
     */
    private function others(array $files, array $declarations, VerifiedProjectData $project, TestLocationData $location, PathResolver $paths): array
    {
        $analysed = array_map(static fn (VerifiedFileData $file): string => $paths->relative($file->path), $project->files);
        $undecided = [];
        foreach ($declarations as $declaration) {
            if (!$declaration->plan->decided) {
                $undecided[$paths->absolute("{$location->path}/{$this->renderer->path($declaration->plan)}")] = true;
            }
        }
        $others = array_filter(
            array_diff_key($this->store->generated($paths->absolute($location->path)), $files),
            static fn (string $source): bool => in_array($source, $analysed, true) || !file_exists($paths->absolute($source)),
        );

        return array_map(static fn (string $path): TestFileReportData => new TestFileReportData($paths->relative($path), isset($undecided[$path]) ? TestFileStateEnum::Retained : TestFileStateEnum::Obsolete, 0), array_keys($others));
    }
}
