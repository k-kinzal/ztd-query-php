<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function array_merge;
use function count;
use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

use function strtoupper;

/**
 * Extracts column definitions, constraints, implicit `rowid`, and table-body expressions from SQLite `CREATE TABLE` nodes.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class TableDefinitionBinder
{
    /**
     * Extracts columns, constraints, and SQLite implicit `rowid` from `create_table_args`.
     */
    public static function buildTableDeclaration(
        QualifiedName $qname,
        RelationKind $kind,
        Node $args,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        string $sql,
        ?Span $span = null,
    ): TableDeclaration {
        $tableConstraints = TableConstraintBinder::extractTableConstraints(NameCodec::childNode($args, 'conslist_opt'), $sql);
        $tablePkCols = [];
        foreach ($tableConstraints['primaryKey'] as $pk) {
            $tablePkCols[] = NameCodec::normalize($pk);
        }
        $withoutRowid = self::hasWithoutRowid(NameCodec::childNode($args, 'table_option_set'));
        $colList = NameCodec::childNode($args, 'columnlist');
        $columns = $colList !== null ? self::extractColumns($colList, $tablePkCols, $sql, $withoutRowid) : [];
        $names = [];
        foreach ($columns as $column) {
            $names[] = $column->name;
        }
        $duplicate = NameCodec::firstDuplicate($names);
        if ($duplicate !== null) {
            $builder->addError(DiagnosticCode::DuplicateColumn, "Duplicate column name: {$duplicate}.", $span ?? NameCodec::spanOf($args));
        }
        $inline = self::collectInlineConstraints($colList, $sql);
        $primaryKey = $tableConstraints['primaryKey'] !== [] ? $tableConstraints['primaryKey'] : self::columnPrimaryKeys($columns);
        self::assertKnownTableOptions(NameCodec::childNode($args, 'table_option_set'));
        TableBodyChecker::assertOnePrimaryKey($qname, $args);
        TableBodyChecker::reportUnknownColumns($columns, $tableConstraints['primaryKey'], $tableConstraints['unique'], $tableConstraints['foreignKeys'], $builder, $span ?? NameCodec::spanOf($args));
        $decl = new TableDeclaration(
            $qname,
            $kind,
            $columns,
            true,
            $span,
            self::buildImplicitColumns($columns, $withoutRowid),
            $primaryKey,
            array_merge($inline['unique'], $tableConstraints['unique']),
            array_merge($inline['foreignKeys'], $tableConstraints['foreignKeys']),
            array_merge($inline['checks'], $tableConstraints['checks']),
        );
        $selfScope = $scope->withRelation(new VisibleRelation($qname->name, VisibleRelation::shapeOf($decl), null, false, $decl));
        self::bindTableExpressions($args, $selfScope, $builder, $sql);

        return $decl;
    }

    /**
     * Collects inline `UNIQUE`, `FOREIGN KEY`, and `CHECK` constraints across all columns in `columnlist`.
     *
     * @return array{unique: list<UniqueConstraint>, foreignKeys: list<ForeignKeyConstraint>, checks: list<CheckConstraint>}
     */
    public static function collectInlineConstraints(?Node $colList, string $sql): array
    {
        $unique = [];
        $foreignKeys = [];
        $checks = [];
        if ($colList === null) {
            return ['unique' => $unique, 'foreignKeys' => $foreignKeys, 'checks' => $checks];
        }
        foreach (self::collectColumnNodes($colList) as [$colNameNode, $cargList]) {
            $nm = NameCodec::childNode($colNameNode, 'nm');
            if ($nm === null) {
                continue;
            }
            $inline = TableConstraintBinder::extractInlineConstraints(NameCodec::extractName($nm), $cargList, $sql);
            $last = array_key_last($foreignKeys);
            if ($inline['earlierDeferral'] !== null && $last !== null) {
                $foreignKeys[$last] = TableConstraintBinder::deferred($foreignKeys[$last], ...$inline['earlierDeferral']);
            }
            $unique = array_merge($unique, $inline['unique']);
            $foreignKeys = array_merge($foreignKeys, $inline['foreignKeys']);
            $checks = array_merge($checks, $inline['checks']);
        }

        return ['unique' => $unique, 'foreignKeys' => $foreignKeys, 'checks' => $checks];
    }

    /**
     * Returns the names of columns marked `primaryKey` in declaration order.
     *
     * @param list<ColumnDeclaration> $columns
     * @return list<string>
     */
    public static function columnPrimaryKeys(array $columns): array
    {
        $primaryKey = [];
        foreach ($columns as $col) {
            if ($col->primaryKey) {
                $primaryKey[] = $col->name;
            }
        }

        return $primaryKey;
    }

    /**
     * Extracts column declarations in order from a left-recursive `columnlist` node.
     *
     * @param list<string> $tablePkCols Normalized lowercase primary key column names
     * @param bool $withoutRowid Whether the table is a WITHOUT ROWID table
     * @return list<ColumnDeclaration>
     */
    public static function extractColumns(Node $colList, array $tablePkCols, string $sql = '', bool $withoutRowid = false): array
    {
        $cols = [];
        foreach (self::collectColumnNodes($colList) as [$colName, $cargList]) {
            $cols[] = self::extractSingleColumn($colName, $cargList, $tablePkCols, $sql, $withoutRowid);
        }

        return $cols;
    }

    /**
     * Collects `[columnname, ?carglist]` pairs in declaration order from a left-recursive `columnlist` node.
     *
     * @return list<array{Node, ?Node}>
     */
    public static function collectColumnNodes(Node $colList): array
    {
        $pairs = [];
        foreach (NameCodec::unroll($colList, static fn (Node $level): ?Node => NameCodec::childNode($level, 'columnlist')) as $level) {
            $colName = NameCodec::childNode($level, 'columnname');
            if ($colName !== null) {
                $pairs[] = [$colName, NameCodec::childNode($level, 'carglist')];
            }
        }

        return $pairs;
    }

    /**
     * Builds one `ColumnDeclaration` from a `(columnname, carglist)` pair.
     *
     * A column that aliases the rowid is filled with the rowid when a row leaves it out, so it has a default, is
     * auto-incremented and is never NULL. Every column of the primary key of a WITHOUT ROWID table is never NULL;
     * the primary key of a rowid table, other than a rowid alias, accepts NULL.
     *
     * @param list<string> $tablePkCols
     * @param bool $withoutRowid Whether the table is a WITHOUT ROWID table
     * @see https://www.sqlite.org/lang_createtable.html#rowid
     * @see https://www.sqlite.org/withoutrowid.html#differences_from_ordinary_rowid_tables
     */
    public static function extractSingleColumn(Node $colName, ?Node $cargList, array $tablePkCols, string $sql = '', bool $withoutRowid = false): ColumnDeclaration
    {
        $nm = NameCodec::childNode($colName, 'nm');
        $name = $nm !== null ? NameCodec::requiredName($nm) : '';
        $rawType = TypeMapper::extractRawType(NameCodec::childNode($colName, 'typetoken'), $sql);
        $flags = self::scanColumnConstraints($cargList, $sql);
        $tablePrimaryKey = in_array(NameCodec::normalize($name), $tablePkCols, true);
        $primaryKey = $flags['primaryKey'] || $tablePrimaryKey;
        $rawType = $rawType === null ? null : TypeMapper::declaredTypeText($rawType);
        $type = TypeMapper::fromDeclaredType($rawType);
        $isIntegerPk = !$withoutRowid
            && $rawType !== null && strtoupper($rawType) === 'INTEGER'
            && (($flags['primaryKey'] && !$flags['descending']) || ($tablePrimaryKey && count($tablePkCols) === 1));
        $nullability = ($flags['notNull'] || $isIntegerPk || ($withoutRowid && $primaryKey)) ? Nullability::NonNull : Nullability::Nullable;

        return new ColumnDeclaration(
            $name,
            $type,
            $nullability,
            $flags['hasDefault'] || $isIntegerPk,
            $flags['generated'],
            $primaryKey,
            NameCodec::spanOf($colName),
            $flags['defaultExpr'],
            $flags['defaultSpan'],
            $flags['autoIncrement'] || $isIntegerPk,
            $flags['generatedExpr'],
            $flags['generatedSpan'],
            $flags['generatedStorage'],
            $flags['unique'],
        );
    }

    /**
     * Scans inline column constraint clauses (`carglist`) into structured flags and spans.
     *
     * @return array{
     *     notNull: bool,
     *     hasDefault: bool,
     *     defaultExpr: ?string,
     *     defaultSpan: ?Span,
     *     generated: bool,
     *     generatedExpr: ?string,
     *     generatedSpan: ?Span,
     *     generatedStorage: ?GeneratedStorage,
     *     primaryKey: bool,
     *     descending: bool,
     *     autoIncrement: bool,
     *     unique: bool
     * }
     */
    public static function scanColumnConstraints(?Node $cargList, string $sql): array
    {
        $flags = [
            'notNull' => false, 'hasDefault' => false, 'defaultExpr' => null, 'defaultSpan' => null,
            'generated' => false, 'generatedExpr' => null, 'generatedSpan' => null, 'generatedStorage' => null,
            'primaryKey' => false, 'descending' => false, 'autoIncrement' => false, 'unique' => false,
        ];
        if ($cargList === null) {
            return $flags;
        }
        foreach ($cargList->find('ccons') as $ccons) {
            if (NameCodec::hasToken($ccons, 'NOT') && NameCodec::hasToken($ccons, 'NULL')) {
                $flags['notNull'] = true;
            }
            if (NameCodec::hasToken($ccons, 'DEFAULT')) {
                $flags['hasDefault'] = true;
                [$flags['defaultExpr'], $flags['defaultSpan']] = TableConstraintBinder::extractDefault($ccons, $sql);
            }
            if (NameCodec::hasToken($ccons, 'PRIMARY')) {
                $flags['primaryKey'] = true;
                $sortOrder = NameCodec::childNode($ccons, 'sortorder');
                $flags['descending'] = $sortOrder !== null && NameCodec::hasToken($sortOrder, 'DESC');
                $autoInc = NameCodec::childNode($ccons, 'autoinc');
                $flags['autoIncrement'] = $flags['autoIncrement'] || ($autoInc !== null && NameCodec::hasToken($autoInc, 'AUTOINCR'));
            }
            $flags['unique'] = $flags['unique'] || NameCodec::hasToken($ccons, 'UNIQUE');
            $genNode = NameCodec::childNode($ccons, 'generated');
            if ($genNode !== null) {
                $flags['generated'] = true;
                [$flags['generatedExpr'], $flags['generatedSpan'], $flags['generatedStorage']] = TableConstraintBinder::extractGenerated($genNode, $sql);
            }
        }

        return $flags;
    }

    /**
     * Extracts normalized column names listed in table-level `PRIMARY KEY (...)` constraints.
     *
     * @return list<string>
     */
    public static function extractTablePrimaryKeys(?Node $consListOpt): array
    {
        if ($consListOpt === null) {
            return [];
        }
        $pkCols = [];
        foreach ($consListOpt->find('tcons') as $tcons) {
            if (!NameCodec::hasToken($tcons, 'PRIMARY')) {
                continue;
            }
            $sortList = NameCodec::childNode($tcons, 'sortlist');
            if ($sortList === null) {
                continue;
            }
            foreach ($sortList->find('expr') as $expr) {
                $tokens = $expr->tokens();
                if (count($tokens) === 1) {
                    $pkCols[] = NameCodec::normalize(NameCodec::unquote($tokens[0]->text));
                }
            }
        }

        return $pkCols;
    }

    /**
     * Stops the analysis at a table option the SQLite language does not define.
     *
     * Table options decide what the table is: `STRICT` changes how values are typed, and `WITHOUT ROWID` removes
     * the rowid. The language defines only those two, spelled as bare words, so a quoted `"rowid"` or `"strict"`
     * is no option either (https://www.sqlite.org/lang_createtable.html). A table with any other option has no
     * meaning the analysis could bind.
     *
     * @throws AnalysisException When an option is not one the language defines
     */
    public static function assertKnownTableOptions(?Node $optionSet): void
    {
        foreach ($optionSet?->find('table_option') ?? [] as $option) {
            $nm = NameCodec::childNode($option, 'nm');
            $text = $nm?->tokens()[0]->text ?? '';
            $known = NameCodec::hasToken($option, 'WITHOUT') ? 'rowid' : 'strict';
            if (strcasecmp($text, $known) !== 0) {
                throw new AnalysisException("'{$text}' is not a table option; the meaning of the table cannot be bound.");
            }
        }
    }

    /**
     * Checks whether `table_option_set` specifies `WITHOUT ROWID`.
     */
    public static function hasWithoutRowid(?Node $optionSet): bool
    {
        if ($optionSet === null) {
            return false;
        }
        foreach ($optionSet->find('table_option') as $opt) {
            if (NameCodec::hasToken($opt, 'WITHOUT')) {
                $nm = NameCodec::childNode($opt, 'nm');
                if ($nm !== null && strtoupper(NameCodec::extractName($nm)) === 'ROWID') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Builds SQLite implicit `rowid` column names unless `WITHOUT ROWID` or an explicit `rowid` column exists.
     *
     * @param list<ColumnDeclaration> $columns
     * @return list<string>
     */
    public static function buildImplicitColumns(array $columns, bool $withoutRowid): array
    {
        if ($withoutRowid) {
            return [];
        }
        $explicit = [];
        foreach ($columns as $col) {
            $explicit[NameCodec::normalize($col->name)] = true;
        }
        $implicit = [];
        foreach (['rowid', '_rowid_', 'oid'] as $candidate) {
            if (!isset($explicit[$candidate])) {
                $implicit[] = $candidate;
            }
        }

        return $implicit;
    }

    /**
     * Binds CHECK, DEFAULT, GENERATED expressions and REFERENCES target tables in a CREATE TABLE body.
     */
    public static function bindTableExpressions(Node $args, Scope $selfScope, StatementAnalysisBuilder $builder, string $sql): void
    {
        foreach ($args->find('ccons') as $ccons) {
            if (NameCodec::hasToken($ccons, 'REFERENCES')) {
                $refNm = NameCodec::childNode($ccons, 'nm');
                if ($refNm !== null) {
                    DdlBinder::recordObjectRef(new QualifiedName(null, NameCodec::requiredName($refNm)), NameCodec::spanOf($refNm), $selfScope, $builder);
                }
            }
            $expr = NameCodec::childNode($ccons, 'expr');
            if ($expr !== null) {
                ExprBinder::bindExpr($expr, $selfScope, $builder, $sql);
            }
            $gen = NameCodec::childNode($ccons, 'generated');
            if ($gen !== null) {
                $genExpr = NameCodec::childNode($gen, 'expr');
                if ($genExpr !== null) {
                    ExprBinder::bindExpr($genExpr, $selfScope, $builder, $sql);
                }
            }
        }
        foreach ($args->find('tcons') as $tcons) {
            if (NameCodec::hasToken($tcons, 'REFERENCES')) {
                $refNm = NameCodec::childNode($tcons, 'nm');
                if ($refNm !== null) {
                    DdlBinder::recordObjectRef(new QualifiedName(null, NameCodec::requiredName($refNm)), NameCodec::spanOf($refNm), $selfScope, $builder);
                }
            }
            $expr = NameCodec::childNode($tcons, 'expr');
            if ($expr !== null) {
                ExprBinder::bindExpr($expr, $selfScope, $builder, $sql);
            }
        }
    }
}
