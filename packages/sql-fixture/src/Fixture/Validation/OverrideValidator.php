<?php

declare(strict_types=1);

namespace SqlFixture\Fixture\Validation;

use SqlFixture\Schema\TableSchema;

/**
 * Rejects overrides that the declared table cannot store.
 *
 */
final class OverrideValidator
{
    /**
     * Refuse an override the table could not hold.
     *
     * Without this a misspelt column is dropped and the real one generated at
     * random, and a null lands in a NOT NULL column to fail much later at the
     * insert. Both look like working fixtures right up until they do not.
     *
     * PHP stores a key that is a decimal integer, such as `'0'`, as an integer, so a column whose name is
     * a decimal integer is overridden by an integer key. Such a key is read as the column name it spells.
     *
     * @param array<mixed> $overrides
     * @throws \SqlFixture\Fixture\Exception\UnknownOverrideColumnException
     * @throws \SqlFixture\Fixture\Exception\NullOverrideException
     * @throws \SqlFixture\Fixture\Exception\GeneratedColumnOverrideException
     */
    public function assertOverridesFitSchema(TableSchema $schema, array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            $columnName = (string) $key;
            $column = $schema->getColumn($columnName);

            if ($column === null) {
                throw new \SqlFixture\Fixture\Exception\UnknownOverrideColumnException($columnName, $schema);
            }

            if ($column->generated) {
                throw new \SqlFixture\Fixture\Exception\GeneratedColumnOverrideException($columnName, $schema);
            }

            if ($value === null && !$column->nullable) {
                throw new \SqlFixture\Fixture\Exception\NullOverrideException($columnName, $schema);
            }
        }
    }
}
