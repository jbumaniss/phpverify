<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Data\ProjectRunData;
use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Enum\ReportFormat;
use PHPVerify\Runner\Exception\ConfigurationException;
use PHPVerify\Runner\Output\ReportOutputInterface;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use Throwable;

/**
 * Runs a verification from source discovery to the report; every entry point uses it.
 */
final readonly class VerificationRunner
{
    private SourceVerifier $verifier;

    /**
     * @param SourceVerifier|null $verifier Source verifier; null uses the Z3 executable named by `PHPVERIFY_Z3`, or `z3`.
     * @param ConfigurationLoader $configurations Reads the configuration.
     * @param SourceFinder $sources Finds the source files.
     */
    public function __construct(
        ?SourceVerifier $verifier = null,
        private ConfigurationLoader $configurations = new ConfigurationLoader(),
        private SourceFinder $sources = new SourceFinder(),
    ) {
        $this->verifier = $verifier ?? new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'));
    }

    /**
     * Verifies what the request selects and writes the report in its format.
     *
     * @param RunRequestData $request Options of the run.
     * @param ReportOutputInterface $output Receives the report.
     * @return int Exit code: 0 verified, 1 disproved, 2 unknown or incomplete.
     */
    public function run(RunRequestData $request, ReportOutputInterface $output): int
    {
        $format = ReportFormat::tryFrom($request->format);
        $report = $format === null
            ? new ReportData([], [ReportFormat::unknown($request->format)])
            : $this->verify($request);
        ($format ?? ReportFormat::Text)->reporter()->report($report, $output);

        return $report->status()->exitCode();
    }

    /**
     * Verifies what the request selects.
     *
     * @param RunRequestData $request Options of the run; its format is not used.
     * @return ReportData Results, and problems for whatever could not be analysed.
     */
    public function verify(RunRequestData $request): ReportData
    {
        $run = $this->project($request);

        return new ReportData(array_map(static fn (VerifiedFileData $file): FileResultData => $file->results(), $run->project->files ?? []), $run->problems);
    }

    /**
     * Verifies what the request selects and keeps the declarations for further use.
     *
     * @param RunRequestData $request Options of the run; its format is not used.
     * @return ProjectRunData Verified project, and problems for whatever could not be analysed.
     */
    public function project(RunRequestData $request): ProjectRunData
    {
        try {
            $selection = $this->sources->find($this->configurations->load($request), $request->workingDirectory);
        } catch (ConfigurationException $exception) {
            return new ProjectRunData(null, [new ProblemData($exception->getMessage())]);
        }

        try {
            $project = $this->verifier->verifiedProject($selection->files);
        } catch (Throwable $exception) {
            return new ProjectRunData(null, [...$selection->problems, new ProblemData("Verification failed: {$exception->getMessage()}")]);
        }

        $unparsed = array_values(array_filter($project->files, static fn (VerifiedFileData $file): bool => $file->error !== null));
        $problems = [...$selection->problems, ...array_map(static fn (VerifiedFileData $file): ProblemData => new ProblemData((string) $file->error, $file->path), $unparsed)];
        if (array_filter($project->files, static fn (VerifiedFileData $file): bool => $file->declarations !== []) === []) {
            $problems[] = new ProblemData('No annotated functions or methods found.');
        }

        return new ProjectRunData($project, $problems);
    }
}
