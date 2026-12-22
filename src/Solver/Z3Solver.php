<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

use RuntimeException;

final readonly class Z3Solver implements Solver
{
    public function __construct(
        private string $binary = 'z3',
        private int $timeoutSeconds = 10,
    ) {
        if ($timeoutSeconds < 1 || $timeoutSeconds > 60) {
            throw new \InvalidArgumentException('Solver timeout must be between 1 and 60 seconds.');
        }
    }

    public function check(array $variables, string $formula): SolverResult
    {
        $script = "(set-option :produce-models true)\n";
        $script .= '(set-option :timeout ' . ($this->timeoutSeconds * 1000) . ")\n";

        foreach ($variables as $name => $sort) {
            $script .= "(declare-const $name $sort)\n";
        }

        $script .= "(assert $formula)\n(check-sat)\n";

        try {
            $output = $this->run($script);
            $status = SolverStatus::tryFrom(trim($output));

            if ($status === null || $status === SolverStatus::Unknown) {
                return new SolverResult(SolverStatus::Unknown, diagnostic: $output);
            }

            if ($status !== SolverStatus::Satisfiable || $variables === []) {
                return new SolverResult($status);
            }

            $model = $this->run($script . '(get-value (' . implode(' ', array_keys($variables)) . "))\n");
            if (!str_starts_with($model, "sat\n")) {
                return new SolverResult($status, diagnostic: 'Counterexample model unavailable.');
            }

            return new SolverResult($status, trim(substr($model, 4)));
        } catch (RuntimeException $exception) {
            return new SolverResult(SolverStatus::Unknown, diagnostic: $exception->getMessage());
        }
    }

    private function run(string $script): string
    {
        $streams = [];
        try {
            for ($i = 0; $i < 3; $i++) {
                $stream = tmpfile();
                if ($stream === false) {
                    throw new RuntimeException('Cannot allocate solver streams.');
                }
                $streams[] = $stream;
            }
            [$input, $output, $error] = $streams;
            if (fwrite($input, $script) !== strlen($script) || !rewind($input)) {
                throw new RuntimeException('Cannot write solver input.');
            }

            $process = @proc_open(
                [$this->binary, '-in', '-smt2', '-T:' . ($this->timeoutSeconds + 1)],
                [$input, $output, $error],
                $pipes,
            );

            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start Z3.');
            }

            $exitCode = proc_close($process);
            rewind($output);
            rewind($error);
            $stdout = trim((string) stream_get_contents($output));
            $stderr = trim((string) stream_get_contents($error));

            if ($exitCode !== 0 || $stderr !== '') {
                throw new RuntimeException('Z3 failed: ' . ($stderr !== '' ? $stderr : $stdout));
            }

            return $stdout;
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
        }
    }
}
