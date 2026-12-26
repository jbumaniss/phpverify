<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Exception\ConfigurationException;

/**
 * Reads the arguments of the standalone `phpverify` command.
 */
final readonly class CommandLine
{
    /** Synopsis shown for invalid arguments. */
    public const string USAGE = 'Usage: phpverify verify [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]';

    /**
     * Turns arguments into a request.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @return RunRequestData Options of the run.
     * @throws ConfigurationException When the command or an option is unknown.
     */
    public function parse(array $arguments, string $workingDirectory): RunRequestData
    {
        if (array_shift($arguments) !== 'verify') {
            throw new ConfigurationException(self::USAGE);
        }

        $paths = [];
        $options = ['config' => [], 'exclude' => [], 'format' => []];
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
            if (preg_match('/^--(config|exclude|format)=(.+)$/s', $argument, $option) !== 1) {
                throw new ConfigurationException("Unknown option {$argument}\n" . self::USAGE);
            }
            $options[$option[1]][] = $option[2];
        }

        return new RunRequestData(
            $workingDirectory,
            $paths,
            $options['exclude'],
            array_pop($options['config']),
            array_pop($options['format']) ?? 'text',
        );
    }
}
