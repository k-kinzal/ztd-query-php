<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function count;
use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Clause\ValueRow;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Span;

use function strtoupper;
use function trim;

/**
 * Constructs span-anchored `InsertClause`, `UpdateClause`, and `DeleteClause` descriptors from MySQL DML CST nodes.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class DmlClauseBinder
{
    /**
     * Finds the target `table_ident` node of a MySQL `INSERT` or `REPLACE` statement across 5.6–9.x grammars.
     */
    public static function findInsertTableIdent(Node $stmt): ?Node
    {
        $direct = NameCodec::firstChild($stmt, ['table_ident']);
        if ($direct !== null) {
            return $direct;
        }
        $cursor = $stmt;
        foreach (['insert2', 'insert_table', 'table_name_with_opt_use_partition', 'table_ident'] as $step) {
            $next = NameCodec::firstChild($cursor, [$step]);
            if ($next !== null) {
                if ($next->name === 'table_ident') {
                    return $next;
                }
                $cursor = $next;
            }
        }

        return NameCodec::firstChild($cursor, ['table_ident']);
    }

    /**
     * Builds an `InsertClause` for a MySQL `INSERT` or `REPLACE` statement (`VALUES`, `SET`, `SELECT`, `ON DUPLICATE KEY UPDATE`).
     *
     * @param list<string> $targetColumns
     */
    public static function buildInsertClause(
        Node $stmt,
        bool $isReplace,
        TableReference $target,
        array $targetColumns,
        ?int $scopeId,
    ): InsertClause {
        $isIgnore = self::hasIgnore($stmt);
        $sourceKind = InsertSourceKind::Values;
        $valueRows = [];
        $querySpan = null;
        $setAssignments = [];
        $ctor = NameCodec::firstChild($stmt, ['insert_from_constructor', 'insert_field_spec']);
        $setList = NameCodec::firstChild($stmt, ['update_list', 'ident_eq_list'])
            ?? ($ctor !== null ? NameCodec::firstChild($ctor, ['ident_eq_list']) : null);
        $querySrc = NameCodec::firstChild($stmt, ['insert_query_expression', 'query_expression', 'select_init', 'create_select']);
        if ($querySrc === null && $ctor !== null) {
            $values = NameCodec::firstChild($ctor, ['insert_values']);
            if ($values !== null) {
                $querySrc = NameCodec::firstChild($values, ['create_select', 'select_init', 'query_expression']);
            }
        }
        if ($setList !== null) {
            $sourceKind = InsertSourceKind::Assignments;
            $setAssignments = self::collectAssignments($setList);
        } elseif ($querySrc !== null) {
            $sourceKind = InsertSourceKind::Query;
            $queryNode = NameCodec::firstChild($querySrc, ['query_expression_with_opt_locking_clauses', 'query_expression', 'select_init', 'create_select']) ?? $querySrc;
            $querySpan = NameCodec::spanOf($queryNode);
        } elseif ($ctor !== null) {
            $valueRows = self::collectValueRows($ctor);
        }
        $upsert = self::extractUpsertClause($stmt);

        return new InsertClause(
            NameCodec::spanOf($stmt),
            $isReplace,
            $isIgnore,
            $target,
            $targetColumns,
            $sourceKind,
            $valueRows,
            $querySpan,
            $setAssignments,
            $upsert,
            null,
            null,
            $scopeId,
        );
    }

    /**
     * Builds an `UpdateClause` for a single-table or multi-table MySQL `UPDATE` statement.
     *
     * @param list<TableReference> $targets
     */
    public static function buildUpdateClause(Node $stmt, array $targets, ?int $scopeId): UpdateClause
    {
        $setList = NameCodec::firstChild($stmt, ['update_list']);
        $assignments = $setList !== null ? self::collectAssignments($setList) : [];
        $tableList = NameCodec::firstChild($stmt, ['table_reference_list', 'join_table_list']);
        $fromSpan = $tableList !== null ? NameCodec::spanOf($tableList) : null;

        return new UpdateClause(
            NameCodec::spanOf($stmt),
            $targets,
            $assignments,
            $fromSpan,
            self::extractWhereSpan($stmt),
            self::extractOrderBySpan($stmt),
            self::extractLimitSpan($stmt),
            null,
            null,
            $scopeId,
        );
    }

    /**
     * Builds a `DeleteClause` for a single-table or multi-table MySQL `DELETE` statement.
     *
     * @param list<TableReference> $targets
     */
    public static function buildDeleteClause(Node $stmt, array $targets, ?int $scopeId): DeleteClause
    {
        $body = NameCodec::firstChild($stmt, ['single_multi']) ?? $stmt;
        $tableList = NameCodec::firstChild($body, ['table_reference_list', 'join_table_list']);
        $singleTable = NameCodec::firstChild($body, ['table_ident']);
        $fromSpan = $tableList !== null
            ? NameCodec::spanOf($tableList)
            : ($singleTable !== null ? NameCodec::spanOf($singleTable) : null);

        return new DeleteClause(
            NameCodec::spanOf($stmt),
            $targets,
            $fromSpan,
            self::extractWhereSpan($body),
            self::extractOrderBySpan($body),
            self::extractLimitSpan($body),
            null,
            null,
            $scopeId,
        );
    }

    /**
     * Extracts `ValueRow` entries from an `insert_from_constructor` or `insert_field_spec` CST node.
     *
     * @return list<ValueRow>
     */
    public static function collectValueRows(Node $ctorNode): array
    {
        $insertValues = NameCodec::firstChild($ctorNode, ['insert_values']) ?? $ctorNode;
        $valuesList = NameCodec::firstChild($insertValues, ['values_list']);
        if ($valuesList === null) {
            return [];
        }
        $rows = [];
        foreach (NameCodec::flattenList($valuesList, ['row_value', 'values_row', 'no_braces']) as $rowNode) {
            $optValues = NameCodec::firstChild($rowNode, ['opt_values', 'values']);
            $valuesNode = $optValues !== null && $optValues->name === 'opt_values'
                ? NameCodec::firstChild($optValues, ['values'])
                : $optValues;
            $valueSpans = [];
            if ($valuesNode !== null) {
                foreach (NameCodec::flattenList($valuesNode, ['expr_or_default', 'expr']) as $valNode) {
                    $valueSpans[] = NameCodec::spanOf($valNode);
                }
            }
            $rows[] = new ValueRow(NameCodec::spanOf($rowNode), $valueSpans);
        }

        return $rows;
    }

    /**
     * Collects `Assignment` descriptors from a MySQL `update_list`, `ident_eq_list`, or `insert_update_list` CST node.
     *
     * @return list<Assignment>
     */
    public static function collectAssignments(Node $updateList): array
    {
        $assignments = [];
        foreach (NameCodec::flattenList($updateList, ['update_elem', 'ident_eq_value', 'insert_update_elem']) as $elem) {
            $lhs = NameCodec::firstChild($elem, ['simple_ident_nospvar', 'simple_ident', 'ident']);
            $rhs = NameCodec::firstChild($elem, ['expr_or_default', 'expr']);
            if ($lhs === null || $rhs === null) {
                continue;
            }
            $parts = NameCodec::identParts($lhs);
            $column = $parts !== [] ? $parts[count($parts) - 1] : NameCodec::ident($lhs);
            $qualifier = count($parts) >= 2 ? $parts[count($parts) - 2] : null;
            $isDefault = strtoupper(NameCodec::tokenText($rhs)) === 'DEFAULT';
            $assignments[] = new Assignment(
                $column,
                $qualifier,
                NameCodec::spanOf($lhs),
                NameCodec::spanOf($rhs),
                $isDefault,
                NameCodec::spanOf($elem),
            );
        }

        return $assignments;
    }

    /**
     * Extracts an `ON DUPLICATE KEY UPDATE` `UpsertClause` when present on an `INSERT` statement.
     */
    public static function extractUpsertClause(Node $stmt): ?UpsertClause
    {
        $onDup = NameCodec::firstChild($stmt, ['opt_insert_update_list', 'opt_insert_update', 'insert_update_list']);
        if ($onDup === null || !NameCodec::hasKeyword($onDup, 'DUPLICATE')) {
            return null;
        }
        $updateList = in_array($onDup->name, ['opt_insert_update_list', 'opt_insert_update'], true)
            ? NameCodec::firstChild($onDup, ['update_list', 'insert_update_list'])
            : $onDup;
        $assignments = $updateList !== null ? self::collectAssignments($updateList) : [];
        [$rowAlias, $rowAliasColumns] = self::extractRowAlias($stmt);

        return new UpsertClause(
            NameCodec::spanOf($onDup),
            UpsertAction::DoUpdate,
            [],
            null,
            null,
            $assignments,
            null,
            $rowAlias,
            $rowAliasColumns,
        );
    }

    /**
     * Extracts the row alias of `INSERT ... AS alias [(col, ...)]` (MySQL 8.0.19 and later) and its column aliases.
     *
     * @return array{?string, list<string>} The alias, or null when the statement declares none, and its column aliases in order.
     */
    public static function extractRowAlias(Node $stmt): array
    {
        $reference = NameCodec::firstChild($stmt, ['opt_values_reference']);
        $ident = $reference !== null ? NameCodec::firstChild($reference, ['ident']) : null;
        if ($reference === null || $ident === null) {
            return [null, []];
        }
        $columns = [];
        $list = NameCodec::firstChild($reference, ['opt_derived_column_list']);
        $idents = $list !== null ? NameCodec::firstChild($list, ['simple_ident_list']) : null;
        foreach ($idents !== null ? NameCodec::flattenList($idents, ['ident']) : [] as $column) {
            $columns[] = NameCodec::ident($column);
        }

        return [NameCodec::ident($ident), $columns];
    }

    /**
     * Extracts the predicate expression span from a `where_clause` or `opt_where_clause` child, if present.
     */
    public static function extractWhereSpan(Node $stmt): ?Span
    {
        $optWhere = NameCodec::firstChild($stmt, ['opt_where_clause', 'where_clause']);
        $where = $optWhere !== null && $optWhere->name === 'opt_where_clause'
            ? NameCodec::firstChild($optWhere, ['where_clause'])
            : $optWhere;
        if ($where === null) {
            return null;
        }
        $expr = NameCodec::firstChild($where, ['expr']);

        return $expr !== null ? NameCodec::spanOf($expr) : NameCodec::spanOf($where);
    }

    /**
     * Extracts the `ORDER BY` item-list span (excluding the `ORDER BY` keywords) when non-empty on a MySQL DML statement.
     */
    public static function extractOrderBySpan(Node $stmt): ?Span
    {
        $optOrder = NameCodec::firstChild($stmt, ['opt_order_clause', 'order_clause']);
        $order = $optOrder !== null && $optOrder->name === 'opt_order_clause'
            ? NameCodec::firstChild($optOrder, ['order_clause'])
            : $optOrder;
        if ($order === null || trim($order->toString(), " \n\r\t\v\x00") === '') {
            return null;
        }
        $list = NameCodec::firstChild($order, ['order_list']);

        return $list !== null ? NameCodec::spanOf($list) : NameCodec::spanOf($order);
    }

    /**
     * Extracts the `LIMIT` options span (excluding the `LIMIT` keyword) when non-empty on a MySQL DML statement.
     */
    public static function extractLimitSpan(Node $stmt): ?Span
    {
        $optLimit = NameCodec::firstChild($stmt, ['opt_simple_limit', 'opt_limit_clause', 'limit_clause', 'delete_limit_clause']);
        if ($optLimit === null || !NameCodec::hasKeyword($optLimit, 'LIMIT')) {
            return null;
        }
        $limitClause = $optLimit->name === 'opt_limit_clause'
            ? (NameCodec::firstChild($optLimit, ['limit_clause']) ?? $optLimit)
            : $optLimit;
        $options = NameCodec::firstChild($limitClause, ['limit_options', 'limit_option']);

        return $options !== null ? NameCodec::spanOf($options) : NameCodec::spanOf($limitClause);
    }

    /**
     * Reports whether an `INSERT` statement specifies the `IGNORE` modifier.
     */
    public static function hasIgnore(Node $stmt): bool
    {
        $optIgnore = NameCodec::firstChild($stmt, ['opt_ignore']);
        if ($optIgnore !== null) {
            return NameCodec::hasKeyword($optIgnore, 'IGNORE');
        }

        return NameCodec::hasKeyword($stmt, 'IGNORE');
    }
}
