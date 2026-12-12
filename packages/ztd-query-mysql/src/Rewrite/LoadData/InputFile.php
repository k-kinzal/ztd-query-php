<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\LoadData;

use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * Reads the file a LOAD DATA statement loads.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class InputFile
{
    /**
     * Returns the contents of the file at a path.
     *
     * @throws UnsupportedSqlException When the file cannot be read.
     */
    public function read(string $path, string $sql): string
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new UnsupportedSqlException($sql, 'LOAD DATA input file is not readable');
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new UnsupportedSqlException($sql, 'LOAD DATA input file could not be read');
        }
        return $contents;
    }
}
