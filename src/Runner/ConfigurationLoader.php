<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use JsonException;
use PHPVerify\Runner\Data\ConfigurationData;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Data\TestLocationData;
use PHPVerify\Runner\Exception\ConfigurationException;

/**
 * Combines the configuration file with the options of one run.
 */
final readonly class ConfigurationLoader
{
    /** Configuration file used when a run names none. */
    public const string DEFAULT_FILE = 'phpverify.json';

    /**
     * Returns the configuration of a run: requested paths replace the configured ones, requested exclusions are added to them.
     *
     * @param RunRequestData $request Options of the run.
     * @return ConfigurationData Configuration with at least one path.
     * @throws ConfigurationException When the configuration file is missing or invalid, or no path is given.
     */
    public function load(RunRequestData $request): ConfigurationData
    {
        $paths = new PathResolver($request->workingDirectory);
        $file = $request->configurationFile ?? self::DEFAULT_FILE;
        $configured = $request->configurationFile !== null || is_file($paths->absolute($file))
            ? $this->read($file, $paths)
            : new ConfigurationData();
        $configuration = new ConfigurationData(
            $request->paths === [] ? $configured->paths : $request->paths,
            [...$configured->excludes, ...$request->excludes],
            $configured->tests,
        );
        if (in_array('', [...$configuration->paths, ...$configuration->excludes], true)) {
            throw new ConfigurationException('Paths and exclusions must not be empty.');
        }
        if ($configuration->paths === []) {
            throw new ConfigurationException('No paths to verify: name files or directories, or list them under "paths" in ' . self::DEFAULT_FILE . '.');
        }

        return $configuration;
    }

    /**
     * Reads a configuration file, whose paths are relative to its own directory.
     *
     * @param string $file Configuration file as written.
     * @param PathResolver $paths Paths of the run.
     * @return ConfigurationData Configuration with paths relative to the working directory.
     * @throws ConfigurationException When the file is missing or invalid.
     */
    private function read(string $file, PathResolver $paths): ConfigurationData
    {
        $path = $paths->absolute($file);
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new ConfigurationException("Cannot read configuration file {$file}.");
        }

        try {
            $values = json_decode($content, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConfigurationException("Invalid configuration file {$file}: {$exception->getMessage()}.");
        }
        if (!$values instanceof \stdClass) {
            throw new ConfigurationException("Invalid configuration file {$file}: it must contain a JSON object.");
        }

        $values = get_object_vars($values);
        $unknown = array_diff(array_keys($values), ['paths', 'exclude', 'tests']);
        if ($unknown !== []) {
            throw new ConfigurationException("Invalid configuration file {$file}: unknown key \"" . reset($unknown) . '".');
        }

        $relative = fn (string $key): array => array_map(
            static fn (string $value): string => $value === '' ? '' : $paths->join(dirname($file), $value),
            $this->strings($values[$key] ?? [], $key, $file),
        );

        return new ConfigurationData($relative('paths'), $relative('exclude'), isset($values['tests']) ? $this->tests($values['tests'], $file, $paths) : null);
    }

    /**
     * Reads the place of generated tests.
     *
     * @param mixed $value Decoded value.
     * @param string $file Configuration file as written.
     * @param PathResolver $paths Paths of the run.
     * @return TestLocationData Directory relative to the working directory, and its namespace.
     * @throws ConfigurationException When it is not an object with exactly a path and a namespace.
     */
    private function tests(mixed $value, string $file, PathResolver $paths): TestLocationData
    {
        $values = $value instanceof \stdClass ? get_object_vars($value) : [];
        ksort($values);
        if (array_keys($values) !== ['namespace', 'path'] || !is_string($values['path']) || !is_string($values['namespace']) || $values['path'] === '') {
            throw new ConfigurationException("Invalid configuration file {$file}: \"tests\" must be an object with a \"path\" and a \"namespace\".");
        }
        $namespace = trim($values['namespace'], '\\');
        if (preg_match('/^([A-Za-z_\x80-\xff][\w\x80-\xff]*(\\\\(?!$)|$))*$/D', $namespace) !== 1) {
            throw new ConfigurationException("Invalid configuration file {$file}: \"{$values['namespace']}\" is not a namespace.");
        }

        return new TestLocationData($paths->join(dirname($file), $values['path']), $namespace);
    }

    /**
     * Checks that a configured value is a list of strings.
     *
     * @param mixed $value Decoded value.
     * @param string $key Key it was found under.
     * @param string $file Configuration file as written.
     * @return list<string> The value.
     * @throws ConfigurationException When it is anything else.
     */
    private function strings(mixed $value, string $key, string $file): array
    {
        if (!is_array($value) || array_filter($value, is_string(...)) !== $value) {
            throw new ConfigurationException("Invalid configuration file {$file}: \"{$key}\" must be a list of strings.");
        }

        return $value;
    }
}
