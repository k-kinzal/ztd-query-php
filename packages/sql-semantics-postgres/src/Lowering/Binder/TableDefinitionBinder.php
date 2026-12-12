<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\TableDeclaration;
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

    /**
     * Binds what a `CREATE TABLE` body refers to.
     *
     * The table named by each `REFERENCES` is recorded, resolving to the table being created when it refers to
     * itself; PostgreSQL rejects a referenced table that does not exist. `CHECK` and generated-column expressions
     * name columns of the table being created and are bound against it.
     */
    public static function bindTableExpressions(Node $stmt, TableDeclaration $decl, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $selfScope = $scope->withRelation(new VisibleRelation($decl->name->name, VisibleRelation::shapeOf($decl), null, false, $decl));
        $catalog = $scope->catalog->resolve($decl->name)->declaration === null ? $scope->catalog->with($decl) : $scope->catalog;
        $catalogScope = new Scope($catalog, $scope->ctes, [], null, $scope->scopeId);
        foreach ([...$stmt->find('ColConstraintElem'), ...$stmt->find('ConstraintElem')] as $elem) {
            $target = NameCodec::childNode($elem, 'qualified_name');
            if ($target !== null && NameCodec::hasToken($elem, 'REFERENCES')) {
                $qname = NameCodec::qualifiedName($target);
                $span = NameCodec::spanOf($target);
                DdlBinder::recordObjectRef($qname, $span, $catalogScope, $builder);
                if ($catalogScope->catalog->resolve($qname)->kind === TableResolutionKind::Missing) {
                    $builder->addError(DiagnosticCode::UnknownTable, 'Relation "' . $qname->toString() . '" does not exist', $span);
                }
            }
            $expr = NameCodec::childNode($elem, 'a_expr');
            if ($expr !== null) {
                ExprBinder::bind($expr, $selfScope, $builder, $sql);
            }
        }
    }
}
