<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Generation\PhpUnit\GeneratedFileMarker;
use PHPVerify\Runner\Enum\TestFileStateEnum;

/**
 * Keeps generated test files without replacing anything a person wrote.
 */
final readonly class TestFileStore
{
    /**
     * @param GeneratedFileMarker $marker Recognises generated files.
     */
    public function __construct(private GeneratedFileMarker $marker = new GeneratedFileMarker()) {}

    /**
     * Compares a file with its generated content.
     *
     * @param string $path Absolute path.
     * @param string $content Generated content.
     * @return TestFileStateEnum Current, Missing, Outdated, Edited or Foreign.
     */
    public function state(string $path, string $content): TestFileStateEnum
    {
        if (!file_exists($path) && !is_link($path)) {
            return TestFileStateEnum::Missing;
        }
        $existing = is_file($path) && is_readable($path) ? (string) file_get_contents($path) : '';

        return match (true) {
            $this->marker->isSame($existing, $content) => TestFileStateEnum::Current,
            $this->marker->isIntact($existing) => TestFileStateEnum::Outdated,
            $this->marker->source($existing) !== null => TestFileStateEnum::Edited,
            default => TestFileStateEnum::Foreign,
        };
    }

    /**
     * Brings a file up to date unless a person wrote or edited it.
     *
     * @param string $path Absolute path.
     * @param string $content Generated content.
     * @param bool $approved Whether it may be replaced even then.
     * @return TestFileStateEnum What was done, or Edited or Foreign when the file was kept.
     * @throws \RuntimeException When the file cannot be written.
     */
    public function store(string $path, string $content, bool $approved): TestFileStateEnum
    {
        $state = $this->state($path, $content);
        $result = match ($state) {
            TestFileStateEnum::Missing => TestFileStateEnum::Created,
            TestFileStateEnum::Outdated => TestFileStateEnum::Updated,
            TestFileStateEnum::Edited, TestFileStateEnum::Foreign => $approved ? TestFileStateEnum::Overwritten : $state,
            default => $state,
        };
        if ($result !== $state) {
            $this->write($path, $content);
        }

        return $result;
    }

    /**
     * Lists the generated files below a directory.
     *
     * @param string $directory Absolute path, which need not exist.
     * @return array<string, string> Recorded source file by absolute path, sorted by path.
     */
    public function generated(string $directory): array
    {
        $files = [];
        $entries = is_dir($directory)
            ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS))
            : [];
        foreach ($entries as $entry) {
            $source = $entry->isFile() && $entry->getExtension() === 'php' && $entry->isReadable()
                ? $this->marker->source((string) file_get_contents((string) $entry))
                : null;
            if ($source !== null) {
                $files[(string) $entry] = $source;
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * Writes a file and the directories above it.
     *
     * @param string $path Absolute path.
     * @param string $content Content.
     * @throws \RuntimeException When it cannot be written completely.
     */
    private function write(string $path, string $content): void
    {
        $directory = dirname($path);
        if ((!is_dir($directory) && !@mkdir($directory, recursive: true) && !is_dir($directory)) || @file_put_contents($path, $content) !== strlen($content)) {
            throw new \RuntimeException('Cannot write the test file.');
        }
    }
}
