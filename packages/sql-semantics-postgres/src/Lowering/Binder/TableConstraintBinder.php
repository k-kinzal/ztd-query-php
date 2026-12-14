<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use SqlParser\Parser\Node;
use SqlSemantics\Platform\PostgreSql\Lowering\ConstraintTiming;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\IndexDeclaration;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

use function trim;

/**
 * Extracts column-level, table-level, and index constraint metadata from PostgreSQL DDL CST nodes.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class TableConstraintBinder
{
    /**
     * Extracts table-level PRIMARY KEY, UNIQUE, FOREIGN KEY, and CHECK constraints from a `CreateStmt`.
     *
     * @return array{primaryKey: list<string>, uniques: list<UniqueConstraint>, foreignKeys: list<ForeignKeyConstraint>, checks: list<CheckConstraint>}
     */
    public static function extractTableConstraints(Node $createStmt, string $sql): array
    {
        $primaryKey = [];
        $uniques = [];
        $foreignKeys = [];
        $checks = [];
        foreach ($createStmt->find('TableConstraint') as $tc) {
            $elem = NameCodec::childNode($tc, 'ConstraintElem');
            if ($elem === null) {
                continue;
            }
            $nameNode = NameCodec::childNode($tc, 'name');
            $name = $nameNode !== null ? NameCodec::extractName($nameNode) : null;
            $span = NameCodec::spanOf($tc);
            if (NameCodec::hasToken($elem, 'PRIMARY')) {
                $primaryKey = self::extractColumnList(NameCodec::childNode($elem, 'columnList'));
            } elseif (NameCodec::hasToken($elem, 'UNIQUE')) {
                $uniques[] = new UniqueConstraint($name, self::extractColumnList(NameCodec::childNode($elem, 'columnList')), $span);
            } elseif (NameCodec::hasToken($elem, 'FOREIGN')) {
                $fk = self::extractForeignKey($elem, $name, self::extractColumnList(NameCodec::childNode($elem, 'columnList')), $span);
                if ($fk !== null) {
                    $foreignKeys[] = $fk;
                }
            } elseif (NameCodec::hasToken($elem, 'CHECK')) {
                $check = self::extractCheck($elem, $name, $span, $sql);
                if ($check !== null) {
                    $checks[] = $check;
                }
            }
        }

        return ['primaryKey' => $primaryKey, 'uniques' => $uniques, 'foreignKeys' => $foreignKeys, 'checks' => $checks];
    }

    /**
     * Extracts inline constraints (DEFAULT, GENERATED, IDENTITY, UNIQUE, REFERENCES, CHECK) from a `columnDef`.
     *
     * @return array{
     *     notNull: bool,
     *     primaryKey: bool,
     *     unique: bool,
     *     hasDefault: bool,
     *     defaultExpression: ?string,
     *     defaultSpan: ?Span,
     *     autoIncrement: bool,
     *     generated: bool,
     *     generatedExpression: ?string,
     *     generatedSpan: ?Span,
     *     generatedStorage: ?GeneratedStorage,
     *     uniques: list<UniqueConstraint>,
     *     foreignKeys: list<ForeignKeyConstraint>,
     *     checks: list<CheckConstraint>,
     * }
     */
    public static function extractColumnConstraints(Node $colDef, string $colName, string $sql): array
    {
        $state = [
            'notNull' => false,
            'primaryKey' => false,
            'unique' => false,
            'hasDefault' => false,
            'defaultExpression' => null,
            'defaultSpan' => null,
            'autoIncrement' => false,
            'generated' => false,
            'generatedExpression' => null,
            'generatedSpan' => null,
            'generatedStorage' => null,
            'uniques' => [],
            'foreignKeys' => [],
            'checks' => [],
        ];
        $attributable = false;
        foreach ($colDef->find('ColConstraint') as $cc) {
            $elem = NameCodec::childNode($cc, 'ColConstraintElem');
            if ($elem === null) {
                $attr = NameCodec::childNode($cc, 'ConstraintAttr');
                $foreignKeys = $state['foreignKeys'];
                $last = array_pop($foreignKeys);
                if ($attr !== null && $attributable && $last !== null) {
                    $state['foreignKeys'] = [...$foreignKeys, ConstraintTiming::deferred($last, [$attr])];
                }
                continue;
            }
            $nameNode = NameCodec::childNode($cc, 'name');
            $cName = $nameNode !== null ? NameCodec::extractName($nameNode) : null;
            $foreignKeys = count($state['foreignKeys']);
            $state = self::applyColumnConstraint($state, $elem, $colName, $cName, NameCodec::spanOf($cc), $sql);
            $attributable = count($state['foreignKeys']) > $foreignKeys;
        }

        return $state;
    }

    /**
     * Applies one `ColConstraintElem` onto the column constraint state array.
     *
     * @param array{
     *     notNull: bool,
     *     primaryKey: bool,
     *     unique: bool,
     *     hasDefault: bool,
     *     defaultExpression: ?string,
     *     defaultSpan: ?Span,
     *     autoIncrement: bool,
     *     generated: bool,
     *     generatedExpression: ?string,
     *     generatedSpan: ?Span,
     *     generatedStorage: ?GeneratedStorage,
     *     uniques: list<UniqueConstraint>,
     *     foreignKeys: list<ForeignKeyConstraint>,
     *     checks: list<CheckConstraint>,
     * } $state
     * @return array{
     *     notNull: bool,
     *     primaryKey: bool,
     *     unique: bool,
     *     hasDefault: bool,
     *     defaultExpression: ?string,
     *     defaultSpan: ?Span,
     *     autoIncrement: bool,
     *     generated: bool,
     *     generatedExpression: ?string,
     *     generatedSpan: ?Span,
     *     generatedStorage: ?GeneratedStorage,
     *     uniques: list<UniqueConstraint>,
     *     foreignKeys: list<ForeignKeyConstraint>,
     *     checks: list<CheckConstraint>,
     * }
     */
    public static function applyColumnConstraint(array $state, Node $elem, string $colName, ?string $constraintName, Span $span, string $sql): array
    {
        if (NameCodec::hasToken($elem, 'NOT') && NameCodec::hasToken($elem, 'NULL_P')) {
            $state['notNull'] = true;
        } elseif (NameCodec::hasToken($elem, 'PRIMARY')) {
            $state['primaryKey'] = true;
            $state['notNull'] = true;
        } elseif (NameCodec::hasToken($elem, 'UNIQUE')) {
            $state['unique'] = true;
            $state['uniques'][] = new UniqueConstraint($constraintName, [$colName], $span);
        } elseif (NameCodec::hasToken($elem, 'DEFAULT')) {
            $state['hasDefault'] = true;
            [$state['defaultExpression'], $state['defaultSpan']] = self::extractDefault($elem, $sql);
        } elseif (NameCodec::hasToken($elem, 'GENERATED')) {
            $state = self::applyGenerated($state, $elem, $sql);
        } elseif (NameCodec::hasToken($elem, 'REFERENCES')) {
            $fk = self::extractForeignKey($elem, $constraintName, [$colName], $span);
            if ($fk !== null) {
                $state['foreignKeys'][] = $fk;
            }
        } elseif (NameCodec::hasToken($elem, 'CHECK')) {
            $check = self::extractCheck($elem, $constraintName, $span, $sql);
            if ($check !== null) {
                $state['checks'][] = $check;
            }
        }

        return $state;
    }

    /**
     * Applies a `GENERATED ... AS IDENTITY` or `GENERATED ALWAYS AS (expr) STORED` constraint element.
     *
     * @param array{
     *     notNull: bool,
     *     primaryKey: bool,
     *     unique: bool,
     *     hasDefault: bool,
     *     defaultExpression: ?string,
     *     defaultSpan: ?Span,
     *     autoIncrement: bool,
     *     generated: bool,
     *     generatedExpression: ?string,
     *     generatedSpan: ?Span,
     *     generatedStorage: ?GeneratedStorage,
     *     uniques: list<UniqueConstraint>,
     *     foreignKeys: list<ForeignKeyConstraint>,
     *     checks: list<CheckConstraint>,
     * } $state
     * @return array{
     *     notNull: bool,
     *     primaryKey: bool,
     *     unique: bool,
     *     hasDefault: bool,
     *     defaultExpression: ?string,
     *     defaultSpan: ?Span,
     *     autoIncrement: bool,
     *     generated: bool,
     *     generatedExpression: ?string,
     *     generatedSpan: ?Span,
     *     generatedStorage: ?GeneratedStorage,
     *     uniques: list<UniqueConstraint>,
     *     foreignKeys: list<ForeignKeyConstraint>,
     *     checks: list<CheckConstraint>,
     * }
     */
    public static function applyGenerated(array $state, Node $elem, string $sql): array
    {
        $state['generated'] = true;
        if (NameCodec::hasToken($elem, 'IDENTITY_P')) {
            $state['hasDefault'] = true;
            $state['notNull'] = true;
            $state['autoIncrement'] = true;

            return $state;
        }
        $exprNode = NameCodec::childNode($elem, 'a_expr');
        if ($exprNode !== null) {
            $exprSpan = NameCodec::spanOf($exprNode);
            $state['generatedSpan'] = $exprSpan;
            $state['generatedExpression'] = self::sliceSql($sql, $exprNode, $exprSpan);
        }
        $state['generatedStorage'] = NameCodec::hasToken($elem, 'VIRTUAL') ? GeneratedStorage::Virtual : GeneratedStorage::Stored;

        return $state;
    }

    /**
     * Extracts `[expression, span]` from a PostgreSQL `DEFAULT b_expr` constraint element.
     *
     * @return array{?string, ?Span}
     */
    public static function extractDefault(Node $elem, string $sql): array
    {
        $exprNode = NameCodec::childNode($elem, 'b_expr') ?? NameCodec::childNode($elem, 'a_expr');
        if ($exprNode === null) {
            return [null, null];
        }
        $span = NameCodec::spanOf($exprNode);

        return [self::sliceSql($sql, $exprNode, $span), $span];
    }

    /**
     * Extracts a `ForeignKeyConstraint` from a `ConstraintElem` or `ColConstraintElem` containing `REFERENCES`.
     *
     * @param list<string> $columns
     */
    public static function extractForeignKey(Node $elem, ?string $name, array $columns, Span $span): ?ForeignKeyConstraint
    {
        $refNameNode = NameCodec::childNode($elem, 'qualified_name');
        if ($refNameNode === null) {
            return null;
        }
        $optColList = NameCodec::childNode($elem, 'opt_column_list');
        $refCols = $optColList !== null ? self::extractColumnList(NameCodec::childNode($optColList, 'columnList')) : [];
        $onDelete = null;
        $onUpdate = null;
        $actions = NameCodec::childNode($elem, 'key_actions');
        if ($actions !== null) {
            $keyDelete = NameCodec::childNode($actions, 'key_delete');
            if ($keyDelete !== null) {
                $onDelete = self::extractReferentialAction(NameCodec::childNode($keyDelete, 'key_action'));
            }
            $keyUpdate = NameCodec::childNode($actions, 'key_update');
            if ($keyUpdate !== null) {
                $onUpdate = self::extractReferentialAction(NameCodec::childNode($keyUpdate, 'key_action'));
            }
        }

        $foreignKey = new ForeignKeyConstraint($name, $columns, NameCodec::qualifiedName($refNameNode), $refCols, $onDelete, $onUpdate, $span);
        $attributes = NameCodec::childNode($elem, 'ConstraintAttributeSpec');

        return $attributes !== null ? ConstraintTiming::deferred($foreignKey, $attributes->find('ConstraintAttributeElem')) : $foreignKey;
    }

    /**
     * Extracts a `CheckConstraint` from a `CHECK (a_expr)` constraint element.
     */
    public static function extractCheck(Node $elem, ?string $name, Span $span, string $sql): ?CheckConstraint
    {
        $exprNode = NameCodec::childNode($elem, 'a_expr');
        if ($exprNode === null) {
            return null;
        }
        $exprSpan = NameCodec::spanOf($exprNode);

        return new CheckConstraint($name, self::sliceSql($sql, $exprNode, $exprSpan), $exprSpan, $span);
    }

    /**
     * Extracts a `ReferentialAction` from a PostgreSQL `key_action` node.
     */
    public static function extractReferentialAction(?Node $actionNode): ?ReferentialAction
    {
        if ($actionNode === null) {
            return null;
        }
        if (NameCodec::hasToken($actionNode, 'CASCADE')) {
            return ReferentialAction::Cascade;
        }
        if (NameCodec::hasToken($actionNode, 'RESTRICT')) {
            return ReferentialAction::Restrict;
        }
        if (NameCodec::hasToken($actionNode, 'SET') && NameCodec::hasToken($actionNode, 'NULL_P')) {
            return ReferentialAction::SetNull;
        }
        if (NameCodec::hasToken($actionNode, 'SET') && NameCodec::hasToken($actionNode, 'DEFAULT')) {
            return ReferentialAction::SetDefault;
        }
        if (NameCodec::hasToken($actionNode, 'NO') && NameCodec::hasToken($actionNode, 'ACTION')) {
            return ReferentialAction::NoAction;
        }

        return null;
    }

    /**
     * Extracts ordered column names from a PostgreSQL `columnList` node.
     *
     * @return list<string>
     */
    public static function extractColumnList(?Node $colList): array
    {
        if ($colList === null) {
            return [];
        }
        $cols = [];
        foreach ($colList->find('columnElem') as $colElem) {
            $id = NameCodec::childNode($colElem, 'ColId');
            if ($id !== null) {
                $cols[] = NameCodec::extractName($id);
            }
        }

        return $cols;
    }

    /**
     * Extracts an `IndexDeclaration` (including partial-index WHERE predicate) from a PostgreSQL `IndexStmt`.
     * An index created without a name is left undeclared: PostgreSQL derives its name from the catalog.
     */
    public static function extractIndex(Node $indexStmt, QualifiedName $table, string $sql): ?IndexDeclaration
    {
        $optUnique = NameCodec::childNode($indexStmt, 'opt_unique');
        $unique = $optUnique !== null && NameCodec::containsToken($optUnique, 'UNIQUE');
        $optName = NameCodec::childNode($indexStmt, 'opt_single_name') ?? NameCodec::childNode($indexStmt, 'name');
        $nameColId = $optName !== null ? (NameCodec::childNode($optName, 'ColId') ?? $optName) : null;
        $indexName = $nameColId !== null && $nameColId->tokens() !== [] ? NameCodec::extractName($nameColId) : '';
        if ($indexName === '') {
            return null;
        }
        $columns = [];
        $params = NameCodec::childNode($indexStmt, 'index_params');
        if ($params !== null) {
            foreach ($params->find('index_elem') as $elem) {
                $colId = NameCodec::childNode($elem, 'ColId');
                $columns[] = $colId !== null ? NameCodec::extractName($colId) : trim($elem->toString(), " \n\r\t\v\x00");
            }
        }
        $whereExpr = null;
        $whereSpan = null;
        $whereNode = NameCodec::childNode($indexStmt, 'where_clause');
        if ($whereNode !== null) {
            $aExpr = NameCodec::childNode($whereNode, 'a_expr');
            if ($aExpr !== null) {
                $whereSpan = NameCodec::spanOf($aExpr);
                $whereExpr = self::sliceSql($sql, $aExpr, $whereSpan);
            }
        }

        return new IndexDeclaration(
            new QualifiedName($table->schema, $indexName),
            $table,
            $columns,
            $unique,
            $whereExpr,
            $whereSpan,
            NameCodec::spanOf($indexStmt),
        );
    }

    /**
     * Extracts trimmed SQL text for a CST node using `$sql` when available, falling back to lossless `toString()`.
     */
    public static function sliceSql(string $sql, Node $node, Span $span): string
    {
        if ($sql !== '' && $span->end > $span->start) {
            return trim($span->slice($sql), " \n\r\t\v\x00");
        }

        return trim($node->toString(), " \n\r\t\v\x00");
    }
}
