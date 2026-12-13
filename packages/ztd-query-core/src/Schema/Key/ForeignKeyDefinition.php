<?php

declare(strict_types=1);

namespace ZtdQuery\Schema\Key;

/**
 * One foreign key: which columns point where, what happens when the parent moves, and when it is checked.
 */
final class ForeignKeyDefinition
{
    /**
     * @param non-empty-list<string> $columns
     * @param list<string> $referencedColumns
     * @param bool $deferred Whether a statement inside a transaction may leave the key dangling until the
     *     transaction commits, as a key declared `DEFERRABLE INITIALLY DEFERRED` may
     */
    public function __construct(
        public readonly array $columns,
        public readonly string $referencedTable,
        public readonly array $referencedColumns,
        public readonly ReferentialAction $onDelete = ReferentialAction::NoAction,
        public readonly ReferentialAction $onUpdate = ReferentialAction::NoAction,
        public readonly bool $deferred = false,
    ) {
    }
}
