<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

/**
 * Resolves the paths of one run without following links.
 */
final readonly class PathResolver
{
    /**
     * @param string $directory Absolute directory relative paths start from.
     */
    public function __construct(private string $directory) {}

    /**
     * Returns the absolute form of a path, with `.` and `..` segments resolved.
     *
     * @param string $path Relative or absolute path or pattern.
     * @return string Absolute path with forward slashes and no trailing slash.
     */
    public function absolute(string $path): string
    {
        $full = str_replace(DIRECTORY_SEPARATOR, '/', $this->isAbsolute($path) ? $path : "{$this->directory}/{$path}");
        $segments = [];
        foreach (explode('/', $full) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return (str_starts_with($full, '/') ? '/' : '') . implode('/', $segments);
    }

    /**
     * Shortens an absolute path below the directory, so that it does not depend on where the project is.
     *
     * @param string $path Relative or absolute path.
     * @return string Normalized path relative to the directory, or absolute when it is elsewhere.
     */
    public function relative(string $path): string
    {
        $absolute = $this->absolute($path);
        $directory = rtrim($this->absolute(''), '/') . '/';

        return str_starts_with($absolute, $directory) ? substr($absolute, strlen($directory)) : $absolute;
    }

    /**
     * Joins a path to the directory it is relative to, keeping it as short as it was written.
     *
     * @param string $directory Directory, relative or absolute.
     * @param string $path Path below it, or an absolute path.
     * @return string Joined path.
     */
    public function join(string $directory, string $path): string
    {
        return $directory === '.' || $this->isAbsolute($path) ? $path : rtrim($directory, '/') . "/{$path}";
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || (DIRECTORY_SEPARATOR === '\\' && preg_match('~^([A-Za-z]:)?[\\\\/]~', $path) === 1);
    }
}
