<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * One write of {@see KeySpace}: a form, the keys of the table, and the rows written into a table that holds two.
 */
final class KeyCase
{
    /**
     * Writes the two rows the table holds before each write.
     */
    public const EXISTING = "INSERT INTO keyed (id, u, v) VALUES (1, 10, 'a'), (2, 20, 'b')";

    /**
     * Reads the rows of the table after the write.
     */
    public const READ = 'SELECT id, u, v FROM keyed ORDER BY id, u';

    /**
     * The rows a write chooses from: the same as row 1, row 1 changed, colliding with row 1 on id and row 2 on u,
     * colliding with row 1 on u alone, a new row, and a new row with no u.
     */
    public const ROWS = ["(1, 10, 'a')", "(1, 10, 'z')", "(1, 20, 'a')", "(3, 10, 'c')", "(3, 30, 'c')", "(3, NULL, 'c')"];

    /**
     * @param list<string> $rows
     */
    public function __construct(
        public readonly KeyForm $form,
        public readonly KeyLayout $layout,
        public readonly array $rows,
    ) {
    }

    /**
     * Returns the statement the case writes.
     */
    public function sql(): string
    {
        return $this->form->sql($this->rows);
    }

    /**
     * Returns the name the case is reported under: the layout of keys and the statement.
     */
    public function name(): string
    {
        return $this->layout->value . ': ' . $this->sql();
    }
}
