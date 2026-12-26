<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Runner\Data\ProblemData;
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
            ? new ReportData([], [new ProblemData("Unknown report format \"{$request->format}\"; use " . implode(' or ', array_column(ReportFormat::cases(), 'value')) . '.')])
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
        try {
            $selection = $this->sources->find($this->configurations->load($request), $request->workingDirectory);
        } catch (ConfigurationException $exception) {
            return new ReportData([], [new ProblemData($exception->getMessage())]);
        }

        try {
            $files = $this->verifier->verifyProject($selection->files);
        } catch (Throwable $exception) {
            return new ReportData([], [...$selection->problems, new ProblemData("Verification failed: {$exception->getMessage()}")]);
        }

        $unparsed = array_values(array_filter($files, static fn (FileResultData $file): bool => $file->error !== null));
        $problems = [...$selection->problems, ...array_map(static fn (FileResultData $file): ProblemData => new ProblemData((string) $file->error, $file->path), $unparsed)];
        $report = new ReportData($files, $problems);

        return $report->results() === []
            ? new ReportData($files, [...$problems, new ProblemData('No annotated functions or methods found.')])
            : $report;
    }
}
