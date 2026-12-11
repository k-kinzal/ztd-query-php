<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Clause\ValueRow;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Span;

/**
 * Extracts span-anchored structured DML clauses (`InsertClause`, `UpdateClause`, `DeleteClause`) from PostgreSQL CST nodes.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class DmlClauseBinder
{
    /**
     * Builds an `InsertClause` for a PostgreSQL `InsertStmt` node.
     *
     * @param list<string> $targetCols
     */
    public static function buildInsertClause(
        Node $stmt,
        TableReference $target,
        array $targetCols,
        ?RowShape $returningShape,
        ?int $scopeId,
    ): InsertClause {
        $rest = NameCodec::childNode($stmt, 'insert_rest');
        $sourceKind = InsertSourceKind::DefaultValues;
        $valueRows = [];
        $querySpan = null;
        if ($rest !== null) {
            $select = NameCodec::childNode($rest, 'SelectStmt');
            if ($select !== null) {
                $values = self::directValuesClause($select);
                if ($values !== null) {
                    $sourceKind = InsertSourceKind::Values;
                    $valueRows = self::collectValueRows($values);
                } else {
                    $sourceKind = InsertSourceKind::Query;
                    $querySpan = NameCodec::spanOf($select);
                }
            }
        }
        $upsert = self::bindUpsert(NameCodec::childNode($stmt, 'opt_on_conflict'));
        $returningSpan = self::extractReturningSpan($stmt);

        return new InsertClause(
            NameCodec::spanOf($stmt),
            false,
            false,
            $target,
            $targetCols,
            $sourceKind,
            $valueRows,
            $querySpan,
            [],
            $upsert,
            $returningSpan,
            $returningShape,
            $scopeId,
        );
    }

    /**
     * Builds an `UpdateClause` for a PostgreSQL `UpdateStmt` node.
     */
    public static function buildUpdateClause(
        Node $stmt,
        TableReference $target,
        ?RowShape $returningShape,
        ?int $scopeId,
    ): UpdateClause {
        $assignments = self::collectAssignments(NameCodec::childNode($stmt, 'set_clause_list'));
        $fromClause = NameCodec::childNode($stmt, 'from_clause');
        $fromList = $fromClause !== null ? NameCodec::childNode($fromClause, 'from_list') : null;
        $fromSpan = $fromList !== null ? NameCodec::spanOf($fromList) : null;
        $whereSpan = self::extractWhereSpan(NameCodec::childNode($stmt, 'where_or_current_clause') ?? NameCodec::childNode($stmt, 'where_clause'));
        $returningSpan = self::extractReturningSpan($stmt);

        return new UpdateClause(
            NameCodec::spanOf($stmt),
            [$target],
            $assignments,
            $fromSpan,
            $whereSpan,
            null,
            null,
            $returningSpan,
            $returningShape,
            $scopeId,
        );
    }

    /**
     * Builds a `DeleteClause` for a PostgreSQL `DeleteStmt` node.
     */
    public static function buildDeleteClause(
        Node $stmt,
        TableReference $target,
        ?RowShape $returningShape,
        ?int $scopeId,
    ): DeleteClause {
        $usingClause = NameCodec::childNode($stmt, 'using_clause');
        $fromList = $usingClause !== null ? NameCodec::childNode($usingClause, 'from_list') : null;
        $fromSpan = $fromList !== null ? NameCodec::spanOf($fromList) : null;
        $whereSpan = self::extractWhereSpan(NameCodec::childNode($stmt, 'where_or_current_clause') ?? NameCodec::childNode($stmt, 'where_clause'));
        $returningSpan = self::extractReturningSpan($stmt);

        return new DeleteClause(
            NameCodec::spanOf($stmt),
            [$target],
            $fromSpan,
            $whereSpan,
            null,
            null,
            $returningSpan,
            $returningShape,
            $scopeId,
        );
    }

    /**
     * Returns the direct `values_clause` when a `SelectStmt` is a plain `VALUES (...)` source without `WITH`/`ORDER BY`/`LIMIT`/set-ops.
     */
    public static function directValuesClause(Node $selectStmt): ?Node
    {
        $noParens = NameCodec::childNode($selectStmt, 'select_no_parens');
        if ($noParens === null) {
            return null;
        }
        if (NameCodec::childNode($noParens, 'with_clause') !== null || NameCodec::childNode($noParens, 'sort_clause') !== null || NameCodec::childNode($noParens, 'select_limit') !== null) {
            return null;
        }
        $simple = NameCodec::childNode($noParens, 'simple_select');
        if ($simple === null) {
            $clause = NameCodec::childNode($noParens, 'select_clause');
            $simple = $clause !== null ? NameCodec::childNode($clause, 'simple_select') : null;
        }

        return $simple !== null ? NameCodec::childNode($simple, 'values_clause') : null;
    }

    /**
     * Collects ordered positional value rows from a left-recursive `values_clause`.
     *
     * @return list<ValueRow>
     */
    public static function collectValueRows(Node $valuesClause): array
    {
        $rows = [];
        foreach ($valuesClause->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'values_clause') {
                foreach (self::collectValueRows($child) as $nested) {
                    $rows[] = $nested;
                }
            } elseif ($child->name === 'expr_list') {
                $row = [];
                foreach (SelectBinder::collectExprList($child) as $expr) {
                    $row[] = NameCodec::spanOf($expr);
                }
                $rows[] = new ValueRow(NameCodec::spanOf($child), $row);
            }
        }

        return $rows;
    }

    /**
     * Extracts an `UpsertClause` from a PostgreSQL `opt_on_conflict` node, or null when empty.
     */
    public static function bindUpsert(?Node $conflict): ?UpsertClause
    {
        if ($conflict === null || !NameCodec::hasToken($conflict, 'CONFLICT')) {
            return null;
        }
        $action = NameCodec::hasToken($conflict, 'UPDATE') ? UpsertAction::DoUpdate : UpsertAction::DoNothing;
        $conflictCols = [];
        $conflictConstraint = null;
        $conflictWhere = null;
        $confExpr = NameCodec::childNode($conflict, 'opt_conf_expr');
        if ($confExpr !== null) {
            if (NameCodec::hasToken($confExpr, 'CONSTRAINT')) {
                $nameNode = NameCodec::childNode($confExpr, 'name');
                $conflictConstraint = $nameNode !== null ? NameCodec::extractName($nameNode) : null;
            } else {
                $params = NameCodec::childNode($confExpr, 'index_params');
                if ($params !== null) {
                    foreach ($params->find('index_elem') as $elem) {
                        $colId = NameCodec::childNode($elem, 'ColId');
                        if ($colId !== null) {
                            $conflictCols[] = NameCodec::extractName($colId);
                        }
                    }
                }
                $conflictWhere = self::extractWhereSpan(NameCodec::childNode($confExpr, 'where_clause'));
            }
        }
        $assignments = self::collectAssignments(NameCodec::childNode($conflict, 'set_clause_list'));
        $whereSpan = self::extractWhereSpan(NameCodec::childNode($conflict, 'where_clause'));

        return new UpsertClause(
            NameCodec::spanOf($conflict),
            $action,
            $conflictCols,
            $conflictConstraint,
            $conflictWhere,
            $assignments,
            $whereSpan,
        );
    }

    /**
     * Extracts ordered `Assignment` entries from a PostgreSQL `set_clause_list` node.
     *
     * @return list<Assignment>
     */
    public static function collectAssignments(?Node $setList): array
    {
        if ($setList === null) {
            return [];
        }
        $result = [];
        foreach (self::collectSetClauses($setList) as $clause) {
            $clauseSpan = NameCodec::spanOf($clause);
            $rhs = NameCodec::childNode($clause, 'a_expr') ?? NameCodec::childNode($clause, 'c_expr');
            $isDefault = NameCodec::hasToken($clause, 'DEFAULT') || ($rhs !== null && NameCodec::hasToken($rhs, 'DEFAULT'));
            $rhsSpan = $rhs !== null ? NameCodec::spanOf($rhs) : $clauseSpan;
            $targets = $clause->find('set_target');
            $rowValues = self::extractTupleValues($rhs);
            foreach ($targets as $idx => $target) {
                $colId = NameCodec::childNode($target, 'ColId');
                if ($colId === null) {
                    continue;
                }
                $valSpan = (count($targets) > 1 && isset($rowValues[$idx])) ? $rowValues[$idx] : $rhsSpan;
                $result[] = new Assignment(
                    NameCodec::extractName($colId),
                    null,
                    NameCodec::spanOf($target),
                    $valSpan,
                    $isDefault,
                    $clauseSpan,
                );
            }
        }

        return $result;
    }

    /**
     * Flattens a left-recursive `set_clause_list` into ordered direct `set_clause` nodes.
     *
     * @return list<Node>
     */
    public static function collectSetClauses(Node $setList): array
    {
        $clauses = [];
        foreach ($setList->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'set_clause_list') {
                foreach (self::collectSetClauses($child) as $nested) {
                    $clauses[] = $nested;
                }
            } elseif ($child->name === 'set_clause') {
                $clauses[] = $child;
            }
        }

        return $clauses;
    }

    /**
     * Extracts per-element spans from an `implicit_row` RHS in a multi-column `(a, b) = (e1, e2)` SET clause.
     *
     * @return list<Span>
     */
    public static function extractTupleValues(?Node $rhs): array
    {
        if ($rhs === null) {
            return [];
        }
        $rows = $rhs->find('implicit_row');
        if ($rows === []) {
            return [];
        }
        $spans = [];
        $exprList = NameCodec::childNode($rows[0], 'expr_list');
        if ($exprList !== null) {
            foreach (SelectBinder::collectExprList($exprList) as $expr) {
                $spans[] = NameCodec::spanOf($expr);
            }
        }
        $tailExpr = NameCodec::childNode($rows[0], 'a_expr');
        if ($tailExpr !== null) {
            $spans[] = NameCodec::spanOf($tailExpr);
        }

        return $spans;
    }

    /**
     * Extracts the predicate expression `Span` from a `where_clause` or `where_or_current_clause`, or null when absent.
     */
    public static function extractWhereSpan(?Node $whereNode): ?Span
    {
        if ($whereNode === null) {
            return null;
        }
        $expr = NameCodec::childNode($whereNode, 'a_expr');

        return $expr !== null ? NameCodec::spanOf($expr) : null;
    }

    /**
     * Extracts the `target_list` projection `Span` from a `returning_clause`, or null when absent.
     */
    public static function extractReturningSpan(Node $stmt): ?Span
    {
        $returning = NameCodec::childNode($stmt, 'returning_clause');
        if ($returning === null) {
            return null;
        }
        $targetList = NameCodec::childNode($returning, 'target_list');

        return $targetList !== null ? NameCodec::spanOf($targetList) : null;
    }
}
