<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Runner\Data\GenerationRequestData;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Exception\ConfigurationException;

/**
 * Reads the arguments of the standalone `phpverify` command.
 */
final readonly class CommandLine
{
    /** Synopsis shown for invalid arguments. */
    public const string USAGE = 'Usage: phpverify verify [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]'
        . "\n       phpverify generate-tests [--check] [--overwrite=FILE]... [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]";

    /**
     * Tells whether the arguments name the command generating tests.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @return bool True for `generate-tests`.
     */
    public function isGeneration(array $arguments): bool
    {
        return ($arguments[0] ?? null) === 'generate-tests';
    }

    /**
     * Turns the arguments of `generate-tests` into a request.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @return GenerationRequestData Options of the run.
     * @throws ConfigurationException When the command or an option is unknown.
     */
    public function parseGeneration(array $arguments, string $workingDirectory): GenerationRequestData
    {
        [$request, $options] = $this->request('generate-tests', ['overwrite'], ['check'], $arguments, $workingDirectory);

        return new GenerationRequestData($request, $options['check'] !== [], $options['overwrite']);
    }

    /**
     * Turns the arguments of `verify` into a request.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @return RunRequestData Options of the run.
     * @throws ConfigurationException When the command or an option is unknown.
     */
    public function parse(array $arguments, string $workingDirectory): RunRequestData
    {
        return $this->request('verify', [], [], $arguments, $workingDirectory)[0];
    }

    /**
     * Reads the options every command has and those one adds.
     *
     * @param string $command Expected command.
     * @param list<string> $valued Further options with a value.
     * @param list<string> $flags Further options without a value.
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @return array{RunRequestData, array<string, list<string>>} Request, and the values given for each option.
     * @throws ConfigurationException When the command or an option is unknown.
     */
    private function request(string $command, array $valued, array $flags, array $arguments, string $workingDirectory): array
    {
        if (array_shift($arguments) !== $command) {
            throw new ConfigurationException(self::USAGE);
        }

        $paths = [];
        $valued = ['config', 'exclude', 'format', ...$valued];
        $options = array_fill_keys([...$valued, ...$flags], []);
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if ($argument === '--') {
                $paths = [...$paths, ...$arguments];
                break;
            }
            if (!str_starts_with($argument, '-')) {
                $paths[] = $argument;
                continue;
            }
            if (in_array($argument, array_map(static fn (string $flag): string => "--{$flag}", $flags), true)) {
                $options[substr($argument, 2)][] = '';
                continue;
            }
            if (preg_match('/^--(' . implode('|', $valued) . ')=(.+)$/s', $argument, $option) !== 1) {
                throw new ConfigurationException("Unknown option {$argument}\n" . self::USAGE);
            }
            $options[$option[1]][] = $option[2];
        }

        return [new RunRequestData(
            $workingDirectory,
            $paths,
            $options['exclude'],
            array_pop($options['config']),
            array_pop($options['format']) ?? 'text',
        ), $options];
    }
}
