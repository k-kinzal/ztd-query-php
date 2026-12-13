<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

/**
 * A foreign key constraint declared inline on a column or at table level.
 *
 * @visibility public
 * @example Inspecting a foreign key constraint target table
 *     (new \SqlSemantics\Schema\ForeignKeyConstraint('fk_orders_user', ['user_id'], new \SqlSemantics\QualifiedName(null, 'users'), ['id'], \SqlSemantics\Schema\ReferentialAction::Cascade))->referencedTable->name // => 'users'
 */
final class ForeignKeyConstraint
{
    /**
     * @param ?string            $name              Optional constraint name.
     * @param list<string>       $columns           Referencing column names in key order.
     * @param QualifiedName      $referencedTable   Referenced table name.
     * @param list<string>       $referencedColumns Referenced column names in key order (empty when omitted to reference the target's primary key).
     * @param ?ReferentialAction $onDelete          Action taken when a referenced row is deleted.
     * @param ?ReferentialAction $onUpdate          Action taken when a referenced key is updated.
     * @param ?Span              $span              Source span of the constraint clause.
     * @param bool               $deferrable        Whether the constraint is declared `DEFERRABLE`, as the dialect reads it.
     * @param bool               $initiallyDeferred Whether the constraint is declared `INITIALLY DEFERRED`.
     */
    public function __construct(
        public readonly ?string $name,
        public readonly array $columns,
        public readonly QualifiedName $referencedTable,
        public readonly array $referencedColumns = [],
        public readonly ?ReferentialAction $onDelete = null,
        public readonly ?ReferentialAction $onUpdate = null,
        public readonly ?Span $span = null,
        public readonly bool $deferrable = false,
        public readonly bool $initiallyDeferred = false,
    ) {
    }
}
