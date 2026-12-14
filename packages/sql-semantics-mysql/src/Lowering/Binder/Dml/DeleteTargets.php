<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder\Dml;

use function array_fill_keys;
use function array_keys;
use function count;
use function in_array;
use function sprintf;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;

/**
 * Matches the tables a multi-table `DELETE` deletes from to the tables of its `FROM` or `USING` clause.
 *
 * A target names a table of the clause; it declares no table of its own. MySQL matches each target against every
 * table of the clause's query block (`multi_delete_table_match()` in MySQL 5.6 to 9.1):
 *
 * - A table with an alias, a CTE, a derived table and a `JSON_TABLE` are matched by their alias (a CTE named without
 *   one by its name), and only by a target that names no database.
 * - A table without an alias is matched by a target of the same name in the same database. A name without a
 *   database is in the current one.
 *
 * Names and databases are compared case-sensitively, as with `lower_case_table_names=0`. MySQL checks the targets
 * while it parses the statement, before it opens any table. A target listed twice (the same name in the same
 * database) is rejected with error 1066 ("Not unique table/alias") before the tables of the clause are read. Once they
 * are, a target that matches no table is rejected with error 1109 ("Unknown table 'x' in MULTI DELETE"), reported as
 * `UnknownDeleteTarget`, and one that matches two tables with error 1066, reported as `DuplicateAlias`. A target
 * rejected so is not a target of the statement.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class DeleteTargets
{
    /**
     * Creates a matcher that reports the targets it cannot match to the builder.
     *
     * @param StatementAnalysisBuilder $builder Accumulator for diagnostics.
     */
    public function __construct(private readonly StatementAnalysisBuilder $builder)
    {
    }

    /**
     * Answers the relations a `DELETE` deletes from, reporting each target that matches no relation or two.
     *
     * A single-table `DELETE` lists no target and deletes from its only table.
     *
     * @param Node  $body     The `delete_stmt` node, or the `single_multi` node of MySQL 5.6, whose `USING` form wraps each target in a `table_alias_ref`.
     * @param Scope $scope    The scope of the statement's `FROM` or `USING` clause.
     * @param int   $position The number of diagnostics recorded before the `FROM` or `USING` clause was bound, where a target listed twice is reported.
     * @return array<int, list<string>> An empty list of assigned columns for each target, keyed by the index of its relation in the scope.
     */
    public function match(Node $body, Scope $scope, int $position): array
    {
        $list = NameCodec::firstChild($body, ['table_alias_ref_list', 'table_wild_list']);
        if ($list === null) {
            return array_fill_keys(array_keys($scope->relations), []);
        }
        $current = $scope->catalog->defaultSchema;
        $targets = [];
        $listed = [];
        foreach (NameCodec::flattenList($list, ['table_ident_opt_wild', 'table_wild_one', 'table_alias_ref']) as $item) {
            $item = NameCodec::firstChild($item, ['table_ident_opt_wild']) ?? $item;
            [$database, $name] = NameCodec::tableIdent($item);
            if (in_array([$name, $database ?? $current], $listed, true)) {
                $this->builder->insertError($position++, DiagnosticCode::DuplicateAlias, sprintf("Not unique table/alias: '%s'.", $name), NameCodec::spanOf($item));

                continue;
            }
            $listed[] = [$name, $database ?? $current];
            $matches = [];
            foreach ($scope->relations as $index => $relation) {
                if (self::names($relation, $database, $name, $current)) {
                    $matches[] = $index;
                }
            }
            if ($matches === []) {
                $this->builder->addError(DiagnosticCode::UnknownDeleteTarget, sprintf("Unknown table '%s' in MULTI DELETE.", $name), NameCodec::spanOf($item));
            } elseif (count($matches) > 1) {
                $this->builder->addError(DiagnosticCode::DuplicateAlias, sprintf("Not unique table/alias: '%s'.", $scope->relations[$matches[1]]->alias), NameCodec::spanOf($item));
            } else {
                $targets[$matches[0]] = [];
            }
        }

        return $targets;
    }

    /**
     * Answers whether a target, `name` or `database.name`, names a relation of the `FROM` or `USING` clause.
     *
     * @param string|null $database The database the target names, or null when it names none.
     * @param string|null $current  The current database.
     */
    public static function names(VisibleRelation $relation, ?string $database, string $name, ?string $current): bool
    {
        $reference = $relation->tableRef;
        if ($reference === null || $reference->alias !== null || $reference->resolution === TableResolutionKind::CommonTable) {
            return $database === null && $relation->alias === $name;
        }

        return $reference->name->name === $name && ($reference->name->schema ?? $current) === ($database ?? $current);
    }
}
