<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Runner\Data\ConfigurationData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Data\SourceSelectionData;

/**
 * Finds and reads the source files of a run.
 *
 * Named files are taken whatever their extension. Directories are searched for `.php` files in name order,
 * without following links. Each file is read once, however often it is named.
 */
final readonly class SourceFinder
{
    /**
     * Selects the configured files.
     *
     * @param ConfigurationData $configuration Paths and exclusions.
     * @param string $workingDirectory Absolute directory relative paths start from.
     * @return SourceSelectionData Files under the paths they were named by, and what could not be read.
     */
    public function find(ConfigurationData $configuration, string $workingDirectory): SourceSelectionData
    {
        $paths = new PathResolver($workingDirectory);
        $excludes = array_map($paths->absolute(...), $configuration->excludes);
        $files = [];
        $problems = [];
        foreach ($configuration->paths as $path) {
            foreach ($this->candidates($path, $paths, $excludes) as $candidate) {
                if ($candidate instanceof ProblemData) {
                    $problems[] = $candidate;
                    continue;
                }

                $absolute = $paths->absolute($candidate);
                $identity = realpath($absolute);
                if (isset($files[$identity])) {
                    continue;
                }

                $source = is_readable($absolute) ? file_get_contents($absolute) : false;
                if ($source === false) {
                    $problems[] = new ProblemData('Cannot read source.', $candidate);
                    continue;
                }
                $files[$identity] = new SourceFileData($candidate, $source);
            }
        }

        return new SourceSelectionData(array_values($files), $problems);
    }

    /**
     * Lists the files one path stands for.
     *
     * @param string $path File or directory as written.
     * @param PathResolver $paths Paths of the run.
     * @param list<string> $excludes Absolute excluded paths and patterns.
     * @return iterable<string|ProblemData> Files, and paths that are missing or cannot be searched.
     */
    private function candidates(string $path, PathResolver $paths, array $excludes): iterable
    {
        $absolute = $paths->absolute($path);
        if (!is_file($absolute) && !is_dir($absolute)) {
            yield new ProblemData("Unknown path: {$path}");
        } elseif ($this->isExcluded($absolute, $excludes)) {
            return;
        } elseif (is_file($absolute)) {
            yield $path;
        } else {
            yield from $this->search($path, $paths, $excludes);
        }
    }

    /**
     * Searches a directory for PHP files.
     *
     * @param string $directory Directory as written.
     * @param PathResolver $paths Paths of the run.
     * @param list<string> $excludes Absolute excluded paths and patterns.
     * @return iterable<string|ProblemData> Files, and directories that cannot be searched.
     */
    private function search(string $directory, PathResolver $paths, array $excludes): iterable
    {
        $absolute = $paths->absolute($directory);
        $entries = is_readable($absolute) ? scandir($absolute) : false;
        if ($entries === false) {
            yield new ProblemData('Cannot read directory.', $directory);

            return;
        }

        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $path = rtrim($directory, '/') . "/{$entry}";
            $target = "{$absolute}/{$entry}";
            if (is_link($target) || $this->isExcluded($target, $excludes)) {
                continue;
            }
            if (is_dir($target)) {
                yield from $this->search($path, $paths, $excludes);
            } elseif (is_file($target) && pathinfo($entry, PATHINFO_EXTENSION) === 'php') {
                yield $path;
            }
        }
    }

    /**
     * Tells whether a path or one of the directories containing it is excluded.
     *
     * @param string $path Absolute path.
     * @param list<string> $excludes Absolute excluded paths and patterns.
     * @return bool True when the segments of an exclusion, where a wildcard stays within one segment, start the path.
     */
    private function isExcluded(string $path, array $excludes): bool
    {
        $segments = explode('/', $path);
        foreach ($excludes as $exclude) {
            $patterns = explode('/', $exclude);
            $matching = array_filter($patterns, static fn (string $pattern, int $index): bool => isset($segments[$index])
                && ($pattern === $segments[$index] || fnmatch($pattern, $segments[$index], FNM_NOESCAPE)), ARRAY_FILTER_USE_BOTH);
            if (count($matching) === count($patterns)) {
                return true;
            }
        }

        return false;
    }
}
