<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

use PHPVerify\Analysis\Smt\SmtBuilder;
use RuntimeException;

/**
 * Solver backed by the Z3 executable, run in SMT-LIB2 mode with a timeout.
 */
readonly class Z3Solver implements Solver
{
    /**
     * @param string $binary Z3 executable name or path.
     * @param int $timeoutSeconds Per-query timeout within the bounds of minimumTimeout() and maximumTimeout().
     * @throws \InvalidArgumentException When the timeout is out of bounds.
     */
    public function __construct(
        private string $binary = 'z3',
        private int $timeoutSeconds = 10,
    ) {
        if ($timeoutSeconds < $this->minimumTimeout() || $timeoutSeconds > $this->maximumTimeout()) {
            throw new \InvalidArgumentException(
                "Solver timeout must be between {$this->minimumTimeout()} and {$this->maximumTimeout()} seconds.",
            );
        }
    }

    /**
     * Returns the smallest accepted timeout.
     *
     * @return int Seconds.
     */
    protected function minimumTimeout(): int
    {
        return 1;
    }

    /**
     * Returns the largest accepted timeout.
     *
     * @return int Seconds.
     */
    protected function maximumTimeout(): int
    {
        return 60;
    }

    /**
     * Returns the command line used to start Z3.
     *
     * @return list<string> Executable and arguments.
     */
    protected function command(): array
    {
        return [$this->binary, '-in', '-smt2', '-T:' . ($this->timeoutSeconds + 1)];
    }

    /** @inheritDoc */
    public function check(array $variables, string $formula): SolverResult
    {
        try {
            return $this->decide($this->script($variables, $formula), $variables);
        } catch (RuntimeException $exception) {
            return new SolverResult(SolverStatus::Unknown, diagnostic: $exception->getMessage());
        }
    }

    /**
     * Builds the SMT-LIB2 script that declares the constants and checks the formula.
     *
     * @param array<string, string> $variables Constant name mapped to its SMT sort.
     * @param string $formula Boolean SMT term to check.
     * @return string SMT-LIB2 script ending with check-sat.
     */
    protected function script(array $variables, string $formula): string
    {
        $declarations = array_map(
            fn (string $name, string $sort): string => "(declare-const $name $sort)\n",
            array_keys($variables),
            $variables,
        );

        return "(set-option :produce-models true)\n"
            . '(set-option :timeout ' . ($this->timeoutSeconds * 1000) . ")\n"
            . implode('', array_map(static fn (string $declaration): string => "{$declaration}\n", SmtBuilder::preamble()))
            . implode('', $declarations)
            . "(assert $formula)\n(check-sat)\n";
    }

    /**
     * Runs the script and interprets the satisfiability answer.
     *
     * @param string $script SMT-LIB2 script ending with check-sat.
     * @param array<string, string> $variables Declared constants, used for the counterexample.
     * @return SolverResult Status, with a counterexample when satisfiable.
     * @throws RuntimeException When Z3 fails.
     */
    private function decide(string $script, array $variables): SolverResult
    {
        $output = $this->run($script);
        $status = SolverStatus::tryFrom($output) ?? SolverStatus::Unknown;

        return match (true) {
            $status === SolverStatus::Unknown => new SolverResult(SolverStatus::Unknown, diagnostic: $output),
            $status !== SolverStatus::Satisfiable || $variables === [] => new SolverResult($status),
            default => $this->counterexample($script, $variables),
        };
    }

    /**
     * Asks Z3 for the values of the declared constants in a satisfying model.
     *
     * @param string $script SMT-LIB2 script known to be satisfiable.
     * @param array<string, string> $variables Declared constants.
     * @return SolverResult Satisfiable result with the model, or a diagnostic when unavailable or cut off by the timeout.
     * @throws RuntimeException When Z3 fails.
     */
    private function counterexample(string $script, array $variables): SolverResult
    {
        $model = $this->run($script . '(get-value (' . implode(' ', array_keys($variables)) . "))\n");

        return str_starts_with($model, "sat\n") && str_ends_with($model, '))')
            ? new SolverResult(SolverStatus::Satisfiable, trim(substr($model, 4)))
            : new SolverResult(SolverStatus::Satisfiable, diagnostic: 'Counterexample model unavailable.');
    }

    /**
     * Runs one SMT-LIB2 script through Z3 using temporary files for all standard streams.
     *
     * @param string $script SMT-LIB2 input.
     * @return string Trimmed standard output.
     * @throws RuntimeException When streams cannot be prepared, Z3 cannot start or Z3 reports an error.
     */
    private function run(string $script): string
    {
        $streams = [];
        try {
            foreach (['input', 'output', 'error'] as $ignored) {
                $streams[] = $this->temporaryStream();
            }
            $this->writeInput($streams[0], $script);

            return $this->execute(...$streams);
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
        }
    }

    /**
     * Opens a temporary read/write stream.
     *
     * @return mixed Stream resource; PHP has no native resource type.
     * @throws RuntimeException When no temporary file can be created.
     */
    private function temporaryStream(): mixed
    {
        return tmpfile() ?: throw new RuntimeException('Cannot allocate solver streams.');
    }

    /**
     * Writes the script to the input stream and rewinds it for reading.
     *
     * @param mixed $input Input stream resource.
     * @param string $script SMT-LIB2 input.
     * @throws RuntimeException When the script cannot be written.
     */
    private function writeInput(mixed $input, string $script): void
    {
        if (fwrite($input, $script) !== strlen($script) || !rewind($input)) {
            throw new RuntimeException('Cannot write solver input.');
        }
    }

    /**
     * Starts Z3 on the prepared streams and waits for it to finish.
     *
     * @param mixed $input Input stream resource.
     * @param mixed $output Output stream resource.
     * @param mixed $error Error stream resource.
     * @return string Trimmed standard output.
     * @throws RuntimeException When Z3 cannot start, exits with an error or writes to standard error.
     */
    private function execute(mixed $input, mixed $output, mixed $error): string
    {
        $process = @proc_open($this->command(), [$input, $output, $error], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start Z3.');
        }

        $exitCode = proc_close($process);
        $stdout = $this->contents($output);
        $stderr = $this->contents($error);
        if ($exitCode !== 0 || $stderr !== '') {
            throw new RuntimeException('Z3 failed: ' . ($stderr !== '' ? $stderr : $stdout));
        }

        return $stdout;
    }

    /**
     * Reads a stream from its beginning.
     *
     * @param mixed $stream Stream resource.
     * @return string Trimmed contents.
     */
    private function contents(mixed $stream): string
    {
        rewind($stream);

        return trim((string) stream_get_contents($stream));
    }
}
