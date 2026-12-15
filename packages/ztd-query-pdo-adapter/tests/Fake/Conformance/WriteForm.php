<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * A statement form of one database that writes rows built from the values a statement gives, for {@see WriteSpace}.
 */
interface WriteForm
{
    /**
     * Returns the name the form is reported under.
     */
    public function label(): string;

    /**
     * Returns the statement that writes the rows into the table, each row given as the SQL of its values.
     *
     * @param list<string> $columns
     * @param list<list<string>> $rows
     */
    public function sql(string $table, array $columns, array $rows): string;

    /**
     * Answers whether a row can write `DEFAULT` for a column.
     */
    public function takesDefault(): bool;

    /**
     * Answers whether the statement writes one row only.
     */
    public function writesOneRow(): bool;

    /**
     * Answers whether what the table already holds can change the statement: a row it collides with.
     */
    public function collides(): bool;
}
