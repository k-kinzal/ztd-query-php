<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * A statement form of one database that writes rows which may collide with the rows of the table, for
 * {@see KeySpace}.
 */
interface KeyForm
{
    /**
     * Returns the statement that writes the rows into `keyed (id, u, v)`, each row given as its VALUES tuple.
     *
     * @param list<string> $rows
     */
    public function sql(array $rows): string;

    /**
     * Answers whether the form is checked against a layout of keys.
     */
    public function fits(KeyLayout $layout): bool;
}
