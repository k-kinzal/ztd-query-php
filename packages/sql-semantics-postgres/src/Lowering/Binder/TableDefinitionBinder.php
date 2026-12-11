<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;

/**
 * Extracts `ColumnDeclaration` metadata from PostgreSQL `CREATE TABLE` and `ALTER TABLE ADD COLUMN` CST nodes.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class TableDefinitionBinder
{
    /**
     * Extracts all column declarations from a `CreateStmt` CST node, applying table-level PRIMARY KEY constraints.
     *
     * @return list<ColumnDeclaration>
     */
    public static function extractColumns(Node $createStmt): array
    {
        $tablePkCols = [];
        foreach ($createStmt->find('TableConstraint') as $tc) {
            $elem = NameCodec::childNode($tc, 'ConstraintElem');
            if ($elem === null || !NameCodec::hasToken($elem, 'PRIMARY')) {
                continue;
            }
            $colList = NameCodec::childNode($elem, 'columnList');
            if ($colList === null) {
                continue;
            }
            foreach ($colList->find('columnElem') as $colElem) {
                $id = NameCodec::childNode($colElem, 'ColId');
                if ($id !== null) {
                    $tablePkCols[] = NameCodec::extractName($id);
                }
            }
        }
        $columns = [];
        foreach ($createStmt->find('columnDef') as $colDef) {
            $col = self::extractColumnDef($colDef, $tablePkCols);
            if ($col !== null) {
                $columns[] = $col;
            }
        }

        return $columns;
    }

    /**
     * Extracts a single `ColumnDeclaration` from a PostgreSQL `columnDef` CST node.
     *
     * @param list<string> $tablePkCols
     */
    public static function extractColumnDef(Node $colDef, array $tablePkCols = []): ?ColumnDeclaration
    {
        $colId = NameCodec::childNode($colDef, 'ColId');
        if ($colId === null) {
            return null;
        }
        $name = NameCodec::extractName($colId);
        $typeNode = NameCodec::childNode($colDef, 'Typename');
        $type = $typeNode !== null ? TypeMapper::fromDeclaredType(TypeMapper::typeText($typeNode)) : TypeHint::unknown();
        $notNull = false;
        $hasDefault = false;
        $generated = false;
        $primaryKey = false;
        foreach ($colDef->find('ColConstraintElem') as $elem) {
            if (NameCodec::hasToken($elem, 'NOT') && NameCodec::hasToken($elem, 'NULL_P')) {
                $notNull = true;
            }
            if (NameCodec::hasToken($elem, 'PRIMARY')) {
                $primaryKey = true;
                $notNull = true;
            }
            if (NameCodec::hasToken($elem, 'DEFAULT')) {
                $hasDefault = true;
            }
            if (NameCodec::hasToken($elem, 'GENERATED')) {
                $generated = true;
                if (NameCodec::hasToken($elem, 'IDENTITY_P')) {
                    $hasDefault = true;
                    $notNull = true;
                }
            }
        }
        $isPrimaryKey = $primaryKey || in_array($name, $tablePkCols, true);
        $nullability = ($notNull || $isPrimaryKey) ? Nullability::NonNull : Nullability::Nullable;

        return new ColumnDeclaration($name, $type, $nullability, $hasDefault, $generated, $isPrimaryKey, NameCodec::spanOf($colDef));
    }
}
