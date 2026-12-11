<?php

declare(strict_types=1);

/**
 * Tracks the temporary mu-plugin directories a test creates, for cleanup.
 */
final class TestDirs
{
    /** @var array<int, string> */
    public static array $dirs = [];

    public static function cleanup(): void
    {
        foreach (self::$dirs as $dir) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($files as $file) {
                $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($dir);
        }

        self::$dirs = [];
    }
}
