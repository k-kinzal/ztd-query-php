<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlParser\Parser\Node;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\StatementKind;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * MySQL's rule that a table has a visible column, applied where the server's release applies it.
 *
 * MySQL refuses a `CREATE TABLE` that declares no column, or only `INVISIBLE` ones, with error 4028 ("A table must
 * have at least one visible column."). Every release reports a column a `CHECK` constraint names that the table does
 * not have before it. Where the rule falls among the other checks depends on the release, as MySQL 8.0.44, 8.1.0,
 * 8.2.0, 8.3.0, 8.4.7, 9.0.1 and 9.1.0 answer:
 *
 * - 8.0 and 8.4 apply it after the table is found not to exist, and after the columns and keys are checked: a table
 *   that exists, a duplicate column, or a key naming a column the table lacks is reported first; a column a generated
 *   column's expression names that the table lacks, and a duplicate `CHECK` constraint name, after.
 * - 8.1 to 8.3, and 9.0 and later, apply it before anything else, even before `IF NOT EXISTS` finds that the table
 *   exists: a table without a visible column is refused whatever else is wrong with the statement.
 *
 * The rule is applied to the columns the statement declares; `CREATE TABLE ... LIKE` and `CREATE TABLE ... AS SELECT`
 * are left to the resolution of the table.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class VisibleColumnRule
{
    /**
     * Applies the rule as the given grammar release, the server's own, does.
     */
    public function __construct(private GrammarRelease $release)
    {
    }

    /**
     * Refuses a `CREATE TABLE` without a visible column, unless MySQL reports another error first.
     *
     * The errors MySQL reports first are left to the caller, which refuses the statement at the first error.
     *
     * @param list<Diagnostic> $errors The statement's errors, in the order the analysis found them
     *
     * @throws InvalidStatementException When the table would have no visible column and MySQL reports that first.
     */
    public function assertVisibleColumn(Statement $statement, array $errors, TableDefinitionRegistry $registry, string $sql): void
    {
        $elements = $this->declaredElements($statement);
        if ($elements === null || $this->hasVisibleColumn($elements)) {
            return;
        }
        $create = $statement->tree()->find('create_table_stmt')[0] ?? $statement->tree();
        foreach ($errors as $error) {
            if ($this->reportedFirst($create, $error)) {
                return;
            }
        }
        $effect = $statement->schemaEffects()[0] ?? null;
        if (!$this->appliedFirst() && $effect !== null && $registry->has((new MutationTableLookup($registry))->tableName($effect->target->name))) {
            return;
        }

        throw new InvalidStatementException($sql, 'no_visible_column', 'A table must have at least one visible column.', new DatabaseError('HY000', 4028, 'A table must have at least one visible column.'));
    }

    /**
     * Answers whether the release applies the rule before it looks for the table and checks the columns and keys.
     */
    public function appliedFirst(): bool
    {
        return match ($this->release) {
            GrammarRelease::MySql5651, GrammarRelease::MySql5744, GrammarRelease::MySql8044, GrammarRelease::MySql847 => false,
            GrammarRelease::MySql810, GrammarRelease::MySql820, GrammarRelease::MySql830, GrammarRelease::MySql901, GrammarRelease::MySql910 => true,
        };
    }

    /**
     * Returns the list of columns and constraints a `CREATE TABLE` declares, or null when the statement declares none
     * or takes its columns from another table or a query.
     */
    public function declaredElements(Statement $statement): ?Node
    {
        if ($statement->kind() !== StatementKind::CreateTable || ($statement->declarations()[0] ?? null)?->querySpan !== null) {
            return null;
        }

        return $statement->tree()->find('table_element_list')[0] ?? null;
    }

    /**
     * Answers whether a column is declared that its last `VISIBLE` or `INVISIBLE` attribute does not hide.
     */
    public function hasVisibleColumn(Node $elements): bool
    {
        foreach ($elements->find('column_def') as $column) {
            $visibility = $column->find('visibility');
            $last = $visibility === [] ? null : $visibility[count($visibility) - 1];
            if ($last?->firstToken()?->name !== 'INVISIBLE_SYM') {
                return true;
            }
        }

        return false;
    }

    /**
     * Answers whether MySQL reports an error before the rule: one in a `CHECK` constraint in every release, and with
     * 8.0 and 8.4 any but one in the expression of a generated column.
     */
    public function reportedFirst(Node $create, Diagnostic $error): bool
    {
        if ($this->within($create->find('check_constraint'), $error)) {
            return true;
        }
        if ($this->appliedFirst()) {
            return false;
        }
        $generated = [];
        foreach ($create->find('field_def') as $field) {
            foreach ([$field, ...$field->find('generated_column_func')] as $owner) {
                foreach ($owner->children as $child) {
                    if ($child instanceof Node && $child->name === 'expr') {
                        $generated[] = $child;
                    }
                }
            }
        }

        return !$this->within($generated, $error);
    }

    /**
     * Answers whether the error lies in the text of one of the nodes.
     *
     * @param list<Node> $nodes
     */
    public function within(array $nodes, Diagnostic $error): bool
    {
        if ($error->span === null) {
            return false;
        }
        foreach ($nodes as $node) {
            $span = $node->span();
            if ($span !== null && $span[0] <= $error->span->start && $error->span->end <= $span[1]) {
                return true;
            }
        }

        return false;
    }
}
