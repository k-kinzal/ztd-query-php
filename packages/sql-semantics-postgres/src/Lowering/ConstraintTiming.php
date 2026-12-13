<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use SqlParser\Parser\Node;
use SqlSemantics\Schema\ForeignKeyConstraint;

/**
 * Reads when PostgreSQL checks a foreign key: at each statement, or at the commit.
 *
 * A key is checked at the commit when it is `DEFERRABLE INITIALLY DEFERRED`.
 * `SET CONSTRAINTS` can move the check of a deferrable key, but that belongs
 * to a session rather than to the declaration, so it is not read here.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class ConstraintTiming
{
    /**
     * Returns the foreign key with the timing its constraint attributes declare, read in order.
     *
     * A column's `ConstraintAttr` applies to the constraint written just before it, and a table constraint carries its
     * own `ConstraintAttributeSpec`. `INITIALLY DEFERRED` without `DEFERRABLE` or `NOT DEFERRABLE` makes the
     * constraint deferrable, as PostgreSQL assumes it does.
     *
     * @param list<Node> $attributes `ConstraintAttr` or `ConstraintAttributeElem` nodes
     */
    public static function deferred(ForeignKeyConstraint $foreignKey, array $attributes): ForeignKeyConstraint
    {
        $deferrable = $foreignKey->deferrable;
        $initiallyDeferred = $foreignKey->initiallyDeferred;
        $sawDeferrability = false;
        foreach ($attributes as $attribute) {
            if (NameCodec::hasToken($attribute, 'DEFERRABLE')) {
                $deferrable = !NameCodec::hasToken($attribute, 'NOT');
                $sawDeferrability = true;
            } elseif (NameCodec::hasToken($attribute, 'INITIALLY')) {
                $initiallyDeferred = NameCodec::hasToken($attribute, 'DEFERRED');
                $deferrable = $deferrable || ($initiallyDeferred && !$sawDeferrability);
            }
        }

        return new ForeignKeyConstraint(
            $foreignKey->name,
            $foreignKey->columns,
            $foreignKey->referencedTable,
            $foreignKey->referencedColumns,
            $foreignKey->onDelete,
            $foreignKey->onUpdate,
            $foreignKey->span,
            $deferrable,
            $initiallyDeferred,
        );
    }
}
