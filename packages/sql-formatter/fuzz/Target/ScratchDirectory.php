<?php

declare(strict_types=1);

namespace Fuzz\Target;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * A directory that SQLite statements run in, emptied so that no statement meets a file an earlier one wrote.
 *
 * Statements run in a subdirectory, so a file named `../name` still lands inside the
 * directory and is removed with everything else.
 */
final class ScratchDirectory
{
    /**
     * Name of the subdirectory statements run in.
     */
    public const WORKSPACE = 'statement';

    /**
     * @param string $path Existing directory owned by this run
     */
    public function __construct(public readonly string $path)
    {
    }

    /**
     * Empties the directory and answers the empty subdirectory a statement runs in.
     *
     * The run ends when the subdirectory cannot be created.
     */
    public function prepare(): string
    {
        $this->clear();
        $workspace = $this->path . '/' . self::WORKSPACE;
        if (!is_dir($workspace) && !mkdir($workspace)) {
            fwrite(STDERR, "Cannot create the directory {$workspace}.\n");
            exit(2);
        }
        return $workspace;
    }

    /**
     * Removes every file and directory inside the directory, keeping the subdirectory statements run in.
     *
     * Symbolic links are removed, never followed. The run ends when an entry cannot be
     * removed, because a later statement would meet it.
     */
    public function clear(): void
    {
        $workspace = $this->path . '/' . self::WORKSPACE;
        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            /** @var SplFileInfo $entry */
            foreach ($entries as $entry) {
                $path = $entry->getPathname();
                if ($path === $workspace) {
                    continue;
                }
                $removed = $entry->isDir() && !$entry->isLink() ? rmdir($path) : unlink($path);
                if (!$removed) {
                    fwrite(STDERR, "Cannot remove {$path} from the scratch directory.\n");
                    exit(2);
                }
            }
        } catch (UnexpectedValueException $failure) {
            fwrite(STDERR, "Cannot read the scratch directory {$this->path}: {$failure->getMessage()}\n");
            exit(2);
        }
    }
}
