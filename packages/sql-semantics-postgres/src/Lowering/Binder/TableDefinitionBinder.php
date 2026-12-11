<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\TypeHint;

/**
 * Extracts `ColumnDeclaration` and table constraint metadata from PostgreSQL `CREATE TABLE` and `ALTER TABLE ADD COLUMN` CST nodes.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class TableDefinitionBinder
{
    /**
     * Extracts columns and inline/table-level constraints from a PostgreSQL `CreateStmt`.
     *
     * @return array{columns: list<ColumnDeclaration>, primaryKey: list<string>, uniques: list<UniqueConstraint>, foreignKeys: list<ForeignKeyConstraint>, checks: list<CheckConstraint>}
     */
    public static function extractDefinition(Node $createStmt, string $sql = ''): array
    {
        $tableConstraints = TableConstraintBinder::extractTableConstraints($createStmt, $sql);
        $tablePkCols = $tableConstraints['primaryKey'];
        $inlinePk = [];
        $uniques = [];
        $foreignKeys = [];
        $checks = [];
        $columns = [];
        foreach ($createStmt->find('columnDef') as $colDef) {
            $colId = NameCodec::childNode($colDef, 'ColId');
            if ($colId === null) {
                continue;
            }
            $name = NameCodec::extractName($colId);
            $colState = TableConstraintBinder::extractColumnConstraints($colDef, $name, $sql);
            $columns[] = self::buildColumnDeclaration($colDef, $name, $colState, $tablePkCols);
            if ($colState['primaryKey']) {
                $inlinePk[] = $name;
            }
            foreach ($colState['uniques'] as $u) {
                $uniques[] = $u;
            }
            foreach ($colState['foreignKeys'] as $fk) {
                $foreignKeys[] = $fk;
            }
            foreach ($colState['checks'] as $ck) {
                $checks[] = $ck;
            }
        }
        foreach ($tableConstraints['uniques'] as $u) {
            $uniques[] = $u;
        }
        foreach ($tableConstraints['foreignKeys'] as $fk) {
            $foreignKeys[] = $fk;
        }
        foreach ($tableConstraints['checks'] as $ck) {
            $checks[] = $ck;
        }

        return [
            'columns' => $columns,
            'primaryKey' => $tablePkCols !== [] ? $tablePkCols : $inlinePk,
            'uniques' => $uniques,
            'foreignKeys' => $foreignKeys,
            'checks' => $checks,
        ];
    }

    /**
     * Extracts all column declarations from a `CreateStmt` CST node, applying table-level PRIMARY KEY constraints.
     *
     * @return list<ColumnDeclaration>
     */
    public static function extractColumns(Node $createStmt, string $sql = ''): array
    {
        return self::extractDefinition($createStmt, $sql)['columns'];
    }

    /**
     * Extracts a single `ColumnDeclaration` from a PostgreSQL `columnDef` CST node.
     *
     * @param list<string> $tablePkCols
     */
    public static function extractColumnDef(Node $colDef, array $tablePkCols = [], string $sql = ''): ?ColumnDeclaration
    {
        $colId = NameCodec::childNode($colDef, 'ColId');
        if ($colId === null) {
            return null;
        }
        $name = NameCodec::extractName($colId);
        $colState = TableConstraintBinder::extractColumnConstraints($colDef, $name, $sql);

        return self::buildColumnDeclaration($colDef, $name, $colState, $tablePkCols);
    }

    /**
     * Assembles a `ColumnDeclaration` from a `columnDef` node and its parsed constraint state.
     *
     * @param array{
     *     notNull: bool,
     *     primaryKey: bool,
     *     unique: bool,
     *     hasDefault: bool,
     *     defaultExpression: ?string,
     *     defaultSpan: ?\SqlSemantics\Span,
     *     autoIncrement: bool,
     *     generated: bool,
     *     generatedExpression: ?string,
     *     generatedSpan: ?\SqlSemantics\Span,
     *     generatedStorage: ?\SqlSemantics\Schema\GeneratedStorage,
     *     uniques: list<UniqueConstraint>,
     *     foreignKeys: list<ForeignKeyConstraint>,
     *     checks: list<CheckConstraint>,
     * } $colState
     * @param list<string> $tablePkCols
     */
    public static function buildColumnDeclaration(Node $colDef, string $name, array $colState, array $tablePkCols): ColumnDeclaration
    {
        $typeNode = NameCodec::childNode($colDef, 'Typename');
        $rawType = $typeNode !== null ? TypeMapper::typeText($typeNode) : null;
        $type = $rawType !== null ? TypeMapper::fromDeclaredType($rawType) : TypeHint::unknown();
        $isSerial = TypeMapper::isSerialType($rawType);
        $isPrimaryKey = $colState['primaryKey'] || in_array($name, $tablePkCols, true);
        $nullability = ($colState['notNull'] || $isPrimaryKey || $isSerial) ? Nullability::NonNull : Nullability::Nullable;

        return new ColumnDeclaration(
            $name,
            $type,
            $nullability,
            $colState['hasDefault'] || $isSerial,
            $colState['generated'],
            $isPrimaryKey,
            NameCodec::spanOf($colDef),
            $colState['defaultExpression'],
            $colState['defaultSpan'],
            $colState['autoIncrement'] || $isSerial,
            $colState['generatedExpression'],
            $colState['generatedSpan'],
            $colState['generatedStorage'],
            $colState['unique'],
        );
    }
}
