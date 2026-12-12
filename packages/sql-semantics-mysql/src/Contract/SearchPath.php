<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Contract;

use InvalidArgumentException;

/**
 * Identifies the current MySQL database searched for unqualified table names.
 *
 * @visibility public
 * @example Naming the session's current database
 *     (new \SqlSemantics\Platform\MySql\Contract\SearchPath('shop'))->schemas // => ['shop']
 */
final class SearchPath
{
    /**
     * @var non-empty-list<string>
     */
    public readonly array $schemas;

    /**
     * @throws InvalidArgumentException When no database or more than one database is supplied, or when a name is empty
     */
    public function __construct(string ...$schemas)
    {
        if (count($schemas) !== 1) {
            throw new InvalidArgumentException('MySQL searches exactly one current database.');
        }
        if ($schemas[0] === '') {
            throw new InvalidArgumentException('A MySQL database name must not be empty.');
        }
        $this->schemas = [$schemas[0]];
    }

    /**
     * Answers the default current database when the caller does not name one.
     */
    public static function default(): self
    {
        return new self('(current)');
    }
}
