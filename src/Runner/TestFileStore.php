<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Generation\PhpUnit\Data\GeneratedFileData;
use PHPVerify\Generation\PhpUnit\GeneratedFileMarker;
use PHPVerify\Generation\PhpUnit\GeneratedTestReader;
use PHPVerify\Runner\Enum\TestFileStateEnum;

/**
 * Keeps generated test files without replacing anything a person wrote.
 */
final readonly class TestFileStore
{
    /**
     * @param GeneratedFileMarker $marker Recognises generated files.
     * @param GeneratedTestReader $tests Lists the tests of generated files.
     */
    public function __construct(private GeneratedFileMarker $marker = new GeneratedFileMarker(), private GeneratedTestReader $tests = new GeneratedTestReader()) {}

    /**
     * Compares a file with its generated content.
     *
     * @param string $path Absolute path.
     * @param GeneratedFileData $file Generated file.
     * @return TestFileStateEnum Current, Missing, Outdated, Retained, Undecided, Edited or Foreign.
     */
    public function state(string $path, GeneratedFileData $file): TestFileStateEnum
    {
        if (!file_exists($path) && !is_link($path)) {
            return TestFileStateEnum::Missing;
        }
        $existing = is_file($path) && is_readable($path) ? (string) file_get_contents($path) : '';

        return match (true) {
            $this->marker->isSame($existing, $file->content) => TestFileStateEnum::Current,
            $this->marker->isIntact($existing) => $this->difference($existing, $file),
            $this->marker->source($existing) !== null => TestFileStateEnum::Edited,
            default => TestFileStateEnum::Foreign,
        };
    }

    /**
     * Brings a file up to date unless a person wrote or edited it, or it has tests that were only not established now.
     *
     * @param string $path Absolute path.
     * @param GeneratedFileData $file Generated file.
     * @param bool $approved Whether it may be replaced even then.
     * @return TestFileStateEnum What was done, or Retained, Undecided, Edited or Foreign when the file was kept.
     * @throws \RuntimeException When the file cannot be written.
     */
    public function store(string $path, GeneratedFileData $file, bool $approved): TestFileStateEnum
    {
        $state = $this->state($path, $file);
        $result = match ($state) {
            TestFileStateEnum::Missing => TestFileStateEnum::Created,
            TestFileStateEnum::Outdated => TestFileStateEnum::Updated,
            TestFileStateEnum::Retained, TestFileStateEnum::Undecided, TestFileStateEnum::Edited, TestFileStateEnum::Foreign => $approved ? TestFileStateEnum::Overwritten : $state,
            default => $state,
        };
        if ($result !== $state) {
            $this->write($path, $file->content);
        }

        return $result;
    }

    /**
     * Tells how an unedited file differs from its generated content.
     *
     * @param string $existing Content of the file.
     * @param GeneratedFileData $file Generated file.
     * @return TestFileStateEnum Outdated when all missing tests are certainly gone, Retained when only tests of undecided methods are missing or chosen differently, otherwise Undecided.
     */
    private function difference(string $existing, GeneratedFileData $file): TestFileStateEnum
    {
        [$old, $new] = [$this->tests->tests($existing), $this->tests->tests($file->content)];
        $isOpen = static fn (string $test): bool => array_filter($file->undecided, static fn (string $name): bool => str_starts_with($test, $name)) !== [];
        $removed = array_keys(array_diff_key($old, $new));
        $open = array_filter($removed, $isOpen);
        $methods = array_map(self::method(...), array_keys($old));
        $changed = array_filter(
            array_keys(array_diff_assoc($new, $old)),
            static fn (string $test): bool => isset($old[$test]) || !$isOpen($test) || !in_array(self::method($test), $methods, true),
        );

        return match (true) {
            $open === [] => TestFileStateEnum::Outdated,
            $open === $removed && $changed === [] => TestFileStateEnum::Retained,
            default => TestFileStateEnum::Undecided,
        };
    }

    /**
     * Returns the method of a test, whose name may also name a data set.
     *
     * @param string $test Name of the test.
     * @return string Name of the method.
     */
    private static function method(string $test): string
    {
        return explode(' ', $test, 2)[0];
    }

    /**
     * Lists the generated files below a directory.
     *
     * @param string $directory Absolute path, which need not exist.
     * @return array<string, string> Recorded source file by absolute path, sorted by path.
     * @throws \UnexpectedValueException When a directory cannot be read.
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
