<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Helper;

use function count;
use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Platform\Sqlite\Lowering\DdlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Lowering\VisibleRelation;

use function strtoupper;

/**
 * Extracts column definitions, constraints, implicit `rowid`, and table-body expressions from SQLite `CREATE TABLE` nodes.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class TableDefExtractor
{
    /**
     * Extracts columns, constraints, and SQLite implicit `rowid` from `create_table_args`.
     */
    public static function buildTableDeclaration(
        QualifiedName $qname,
        RelationKind $kind,
        Node $args,
        Scope $scope,
        OverlayBuilder $builder,
        string $sql,
        ?Span $span = null,
    ): TableDeclaration {
        $tablePkCols = self::extractTablePrimaryKeys(NameCodec::childNode($args, 'conslist_opt'));
        $colList = NameCodec::childNode($args, 'columnlist');
        $columns = $colList !== null ? self::extractColumns($colList, $tablePkCols) : [];
        $withoutRowid = self::hasWithoutRowid(NameCodec::childNode($args, 'table_option_set'));
        $implicit = self::buildImplicitColumns($columns, $withoutRowid);
        $decl = new TableDeclaration($qname, $kind, $columns, true, $span, $implicit);
        $selfScope = $scope->withRelation(new VisibleRelation($qname->name, VisibleRelation::shapeOf($decl), null, false, $decl));
        self::bindTableExpressions($args, $selfScope, $builder, $sql);

        return $decl;
    }

    /**
     * Extracts column declarations in order from a left-recursive `columnlist` node.
     *
     * @param list<string> $tablePkCols Normalized lowercase primary key column names
     * @return list<ColumnDeclaration>
     */
    public static function extractColumns(Node $colList, array $tablePkCols): array
    {
        $cols = [];
        $prev = NameCodec::childNode($colList, 'columnlist');
        if ($prev !== null) {
            $cols = self::extractColumns($prev, $tablePkCols);
        }
        $colName = NameCodec::childNode($colList, 'columnname');
        $cargList = NameCodec::childNode($colList, 'carglist');
        if ($colName !== null) {
            $cols[] = self::extractSingleColumn($colName, $cargList, $tablePkCols);
        }

        return $cols;
    }

    /**
     * Builds one `ColumnDeclaration` from a `(columnname, carglist)` pair.
     *
     * @param list<string> $tablePkCols
     */
    public static function extractSingleColumn(Node $colName, ?Node $cargList, array $tablePkCols): ColumnDeclaration
    {
        $nm = NameCodec::childNode($colName, 'nm');
        $name = $nm !== null ? NameCodec::extractName($nm) : '';
        $rawType = TypeMapper::extractRawType(NameCodec::childNode($colName, 'typetoken'));
        $type = TypeMapper::fromDeclaredType($rawType);
        $notNull = false;
        $hasDefault = false;
        $generated = false;
        $primaryKey = in_array(NameCodec::normalize($name), $tablePkCols, true);
        if ($cargList !== null) {
            foreach ($cargList->find('ccons') as $ccons) {
                if (NameCodec::hasToken($ccons, 'NOT') && NameCodec::hasToken($ccons, 'NULL')) {
                    $notNull = true;
                }
                if (NameCodec::hasToken($ccons, 'DEFAULT')) {
                    $hasDefault = true;
                }
                if (NameCodec::hasToken($ccons, 'PRIMARY')) {
                    $primaryKey = true;
                }
                if (NameCodec::childNode($ccons, 'generated') !== null) {
                    $generated = true;
                }
            }
        }
        $isIntegerPk = $primaryKey && $rawType !== null && strtoupper($rawType) === 'INTEGER';
        $nullability = ($notNull || $isIntegerPk) ? Nullability::NonNull : Nullability::Nullable;

        return new ColumnDeclaration($name, $type, $nullability, $hasDefault || $isIntegerPk, $generated, $primaryKey, NameCodec::spanOf($colName));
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
    public static function bindTableExpressions(Node $args, Scope $selfScope, OverlayBuilder $builder, string $sql): void
    {
        foreach ($args->find('ccons') as $ccons) {
            if (NameCodec::hasToken($ccons, 'REFERENCES')) {
                $refNm = NameCodec::childNode($ccons, 'nm');
                if ($refNm !== null) {
                    DdlBinder::recordObjectRef(new QualifiedName(null, NameCodec::extractName($refNm)), NameCodec::spanOf($refNm), $selfScope, $builder);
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
                    DdlBinder::recordObjectRef(new QualifiedName(null, NameCodec::extractName($refNm)), NameCodec::spanOf($refNm), $selfScope, $builder);
                }
            }
            $expr = NameCodec::childNode($tcons, 'expr');
            if ($expr !== null) {
                ExprBinder::bindExpr($expr, $selfScope, $builder, $sql);
            }
        }
    }
}
