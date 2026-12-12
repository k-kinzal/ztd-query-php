<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Contract;

use InvalidArgumentException;

/**
 * Ordered list of schema names searched for unqualified table and view references.
 *
 * @visibility public
 * @example Default SQLite search path
 *     \SqlSemantics\Platform\Sqlite\Contract\SearchPath::default()->schemas // => ['temp', 'main']
 */
final class SearchPath
{
    /**
     * @var list<string>
     */
    public readonly array $schemas;

    /**
     * Builds a search path from one or more non-empty schema names.
     *
     * @param string ...$schemas Schema names in resolution order
     *
     * @throws InvalidArgumentException When no schemas are provided or any schema name is empty
     */
    public function __construct(string ...$schemas)
    {
        if ($schemas === []) {
            throw new InvalidArgumentException('A search path must contain at least one schema name.');
        }
        $list = [];
        foreach ($schemas as $schema) {
            if ($schema === '') {
                throw new InvalidArgumentException('A search path schema name must not be empty.');
            }
            $list[] = $schema;
        }
        $this->schemas = $list;
    }

    /**
     * Returns the default SQLite search path (`temp`, `main`).
     */
    public static function default(): self
    {
        return new self('temp', 'main');
    }
}
