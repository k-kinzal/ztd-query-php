<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\RelationKind;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Schema\Create\TableElements;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * MySQL's checks of a `CREATE TABLE` that declares its columns, in the order the server's release applies them.
 *
 * ZTD never sends a `CREATE TABLE` to MySQL, so it refuses one itself at the error MySQL raises first. MySQL 8.0.44,
 * 8.4.7 and 9.1.0 check in this order, except for the rule that a table has a visible column (error 4028):
 *
 * 1. The `CHECK` constraints: first one declared with a column that names another column (error 3813), then one
 *    naming a column the table lacks (error 3820). Unnamed constraints are numbered `<table>_chk_<n>` in the order
 *    they are declared.
 * 2. The table already exists: MySQL looks no further, refusing it (error 1050) or, with `IF NOT EXISTS`, doing
 *    nothing. The resolution of the table answers that.
 * 3. A column declared twice (error 1060).
 * 4. The keys, as {@see CreateTableKeys} checks them.
 * 5. The foreign keys, as {@see self::foreignKeys()} checks them.
 * 6. 8.0 and 8.4 apply the visible column rule here; 8.1 to 8.3, and 9.0 and later, apply it right after the
 *    `CHECK` constraints.
 * 7. A `CHECK` constraint name declared twice (error 3822).
 * 8. What remains is left to {@see StatementValidator}: a column a generated column's expression names that the table
 *    lacks.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class CreateTableChecks
{
    /**
     * Applies the checks as the given grammar release, the server's own, does.
     */
    public function __construct(private GrammarRelease $release)
    {
    }

    /**
     * Refuses a `CREATE TABLE` at the first check it fails, in the order the release checks.
     *
     * @param list<Diagnostic> $errors The statement's errors, in the order the analysis found them
     * @param list<string>|null $queryColumns The names of the columns the query of `CREATE TABLE ... AS SELECT`
     *                                        returns, or null when there is no query or it was not analyzed
     *
     * @return bool Whether the statement's remaining errors are to be checked: false when the table exists, which
     *              MySQL finds before them, and the resolution of the table answers
     *
     * @throws InvalidStatementException At the first check the statement fails.
     */
    public function assertValid(Statement $statement, array $errors, TableDefinitionRegistry $registry, string $sql, ?array $queryColumns = null): bool
    {
        $elements = $this->declaredElements($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        if ($effect === null) {
            return true;
        }
        $table = $effect->target->name;
        if ($elements === null) {
            $this->assertVisibleQueryColumns($statement, $errors, $registry->has((new MutationTableLookup($registry))->tableName($table)), $sql, $queryColumns);

            return true;
        }
        foreach ($this->order() as $check) {
            $refusal = match ($check) {
                'checks' => $this->checkConstraints($statement, $elements, $table, $sql),
                'visible' => $elements->hasVisibleColumn() ? null : self::refusal($sql, 'no_visible_column', 'HY000', 4028, 'A table must have at least one visible column.'),
                'exists' => $registry->has((new MutationTableLookup($registry))->tableName($table)) ? false : null,
                'columns' => $this->duplicateColumn($errors, $sql),
                'keys' => (new CreateTableKeys($elements, $errors, $sql))->refusal(),
                'foreign' => $this->foreignKeys($statement, $elements, $table, $effect->declaration?->kind === RelationKind::TemporaryTable, $sql),
                'names' => $this->checkNames($elements, $table, $sql),
            };
            if ($refusal === false) {
                return false;
            }
            if ($refusal !== null) {
                throw $refusal;
            }
        }

        return true;
    }

    /**
     * Refuses, as 8.0 and 8.4 do, a `CREATE TABLE ... AS SELECT` that declares only `INVISIBLE` columns and whose
     * query returns no column of another name, so that the table would have no visible column (error 4028).
     *
     * A column the query returns takes the declaration of the column of its name. Later releases create such a table.
     * Only a statement that declares nothing but columns, holds no other error and creates a table that does not
     * exist is refused; ZTD does not simulate the others, which declare columns as well as a query.
     *
     * @param list<Diagnostic> $errors
     * @param list<string>|null $queryColumns
     *
     * @throws InvalidStatementException When the table would have no visible column.
     */
    public function assertVisibleQueryColumns(Statement $statement, array $errors, bool $exists, string $sql, ?array $queryColumns): void
    {
        $list = $statement->tree()->find('table_element_list')[0] ?? null;
        if ($this->visibleFirst() || $exists || $errors !== [] || $list === null || $queryColumns === null || $queryColumns === []) {
            return;
        }
        $elements = TableElements::of($list);
        if ($elements->keys !== [] || $elements->checks !== [] || $elements->hasVisibleColumn()) {
            return;
        }
        $declared = array_map(static fn (array $column): string => strtolower($column['name']), $elements->columns);
        foreach ($queryColumns as $column) {
            if (!in_array(strtolower($column), $declared, true)) {
                return;
            }
        }

        throw self::refusal($sql, 'no_visible_column', 'HY000', 4028, 'A table must have at least one visible column.');
    }

    /**
     * Returns the checks in the order the release applies them.
     *
     * @return list<'checks'|'visible'|'exists'|'columns'|'keys'|'foreign'|'names'>
     */
    public function order(): array
    {
        return $this->visibleFirst()
            ? ['checks', 'visible', 'exists', 'columns', 'keys', 'foreign', 'names']
            : ['checks', 'exists', 'columns', 'keys', 'foreign', 'visible', 'names'];
    }

    /**
     * Answers whether the release applies the visible column rule before it looks for the table and checks the
     * columns and keys, as 8.1 to 8.3 and 9.0 and later do.
     */
    public function visibleFirst(): bool
    {
        return match ($this->release) {
            GrammarRelease::MySql5651, GrammarRelease::MySql5744, GrammarRelease::MySql8044, GrammarRelease::MySql847 => false,
            GrammarRelease::MySql810, GrammarRelease::MySql820, GrammarRelease::MySql830, GrammarRelease::MySql901, GrammarRelease::MySql910 => true,
        };
    }

    /**
     * Answers whether the release makes a foreign key of a column's `REFERENCES` attribute, and references the
     * primary key of the referenced table when a foreign key names no referenced columns, as 9.0 and later do.
     */
    public function referencesPrimaryKeys(): bool
    {
        return in_array($this->release, [GrammarRelease::MySql901, GrammarRelease::MySql910], true);
    }

    /**
     * Returns the columns and constraints a `CREATE TABLE` declares, or null when the statement takes its columns
     * from another table or a query.
     */
    public function declaredElements(Statement $statement): ?TableElements
    {
        if ($statement->kind() !== StatementKind::CreateTable || ($statement->declarations()[0] ?? null)?->querySpan !== null) {
            return null;
        }
        $list = $statement->tree()->find('table_element_list')[0] ?? null;

        return $list === null ? null : TableElements::of($list, $this->referencesPrimaryKeys());
    }

    /**
     * Refuses a `CHECK` constraint that, declared with a column, names another column (error 3813), then one that
     * names a column the table lacks (error 3820).
     */
    public function checkConstraints(Statement $statement, TableElements $elements, string $table, string $sql): ?InvalidStatementException
    {
        $names = self::checkConstraintNames($elements, $table);
        foreach ($elements->checks as $index => $check) {
            $column = $check['column'];
            if ($column === null) {
                continue;
            }
            foreach (self::columnReferences($statement, $check['node']) as $reference) {
                if (strcasecmp($reference->name, $column) !== 0) {
                    return self::refusal($sql, 'check_constraint_column', 'HY000', 3813, sprintf("Column check constraint '%s' references other column.", $names[$index]));
                }
            }
        }
        foreach ($elements->checks as $index => $check) {
            foreach (self::columnReferences($statement, $check['node']) as $reference) {
                if ($reference->resolution === ColumnResolutionKind::Missing) {
                    return self::refusal($sql, 'check_constraint_column', 'HY000', 3820, sprintf("Check constraint '%s' refers to non-existing column '%s'.", $names[$index], $reference->name));
                }
            }
        }

        return null;
    }

    /**
     * Refuses a `CHECK` constraint named as an earlier one is, the case of letters aside (error 3822).
     */
    public function checkNames(TableElements $elements, string $table, string $sql): ?InvalidStatementException
    {
        $seen = [];
        foreach (self::checkConstraintNames($elements, $table) as $name) {
            if (isset($seen[strtolower($name)])) {
                return self::refusal($sql, 'duplicate_check_constraint', 'HY000', 3822, sprintf("Duplicate check constraint name '%s'.", $name));
            }
            $seen[strtolower($name)] = true;
        }

        return null;
    }

    /**
     * Returns the name of each `CHECK` constraint: its own, or `<table>_chk_<n>` for the n-th unnamed one.
     *
     * @return list<string>
     */
    public static function checkConstraintNames(TableElements $elements, string $table): array
    {
        $number = 1;

        return array_map(static function (array $check) use ($table, &$number): string {
            return $check['name'] ?? sprintf('%s_chk_%d', $table, $number++);
        }, $elements->checks);
    }

    /**
     * Refuses a column declared twice (error 1060), as the analysis reports it.
     *
     * @param list<Diagnostic> $errors
     */
    public function duplicateColumn(array $errors, string $sql): ?InvalidStatementException
    {
        foreach ($errors as $error) {
            if ($error->code === DiagnosticCode::DuplicateColumn) {
                return new InvalidStatementException($sql, $error->code->value, $error->message);
            }
        }

        return null;
    }

    /**
     * Refuses the first foreign key MySQL refuses, in the order they are declared: one of a temporary table (error
     * 1215), one referencing as many columns as it has (error 1239), one named as an earlier one is, the case of
     * letters aside (error 1826), one referencing a table that does not exist (error 1824) or a column the referenced
     * table lacks (error 3734).
     *
     * An unnamed foreign key is named `<table>_ibfk_<n>`, counting unnamed ones. A table of an engine that keeps no
     * foreign keys is refused only for the first two. A foreign key naming no referenced columns references, with
     * 9.0 and later, the primary key of the referenced table, and is refused when there is none (error 1239); the
     * primary key of a table whose columns are not all known is taken to match.
     */
    public function foreignKeys(Statement $statement, TableElements $elements, string $table, bool $temporary, string $sql): ?InvalidStatementException
    {
        $kept = TableElements::keepsForeignKeys($statement->tree());
        $names = [];
        $number = 1;
        foreach ($elements->keys as $key) {
            if ($key['type'] !== 'foreign') {
                continue;
            }
            if ($temporary) {
                return self::refusal($sql, 'foreign_key_definition', 'HY000', 1215, 'Cannot add foreign key constraint');
            }
            $references = TableElements::child($key['node'], 'references');
            $span = $references?->span();
            $reference = $span === null ? null : ($statement->tableReferencesIn(new Span($span[0], $span[1]))[0] ?? null);
            $columns = TableElements::referencedColumns($references);
            if ($columns === [] && $this->referencesPrimaryKeys()) {
                $declaration = $reference?->declaration;
                $columns = $declaration === null ? [] : ($declaration->complete ? $declaration->primaryKey : $key['columns']);
            }
            if (count($columns) !== count($key['columns'])) {
                return CreateTableKeys::mismatch($key['name'], $sql);
            }
            $name = $key['name'] ?? sprintf('%s_ibfk_%d', $table, $number++);
            if ($kept && isset($names[strtolower($name)])) {
                return self::refusal($sql, 'duplicate_foreign_key', 'HY000', 1826, sprintf("Duplicate foreign key constraint name '%s'", $name));
            }
            $names[strtolower($name)] = true;
            $refusal = $kept && $reference !== null ? self::referenced($reference, $columns, $name, $sql) : null;
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Refuses a foreign key referencing a table that does not exist (error 1824), or a column that the referenced
     * table, when all its columns are known, lacks (error 3734).
     *
     * @param list<?string> $columns The referenced columns; null for one that is not known
     */
    public static function referenced(TableReference $reference, array $columns, string $name, string $sql): ?InvalidStatementException
    {
        if ($reference->declaration === null) {
            return self::refusal($sql, 'foreign_key_table', 'HY000', 1824, sprintf("Failed to open the referenced table '%s'", $reference->name->name));
        }
        foreach ($reference->declaration->complete ? $columns : [] as $column) {
            if ($column !== null && $reference->declaration->findColumns($column) === []) {
                return self::refusal($sql, 'foreign_key_column', 'HY000', 3734, sprintf("Failed to add the foreign key constraint. Missing column '%s' for constraint '%s' in the referenced table '%s'", $column, $name, $reference->name->name));
            }
        }

        return null;
    }

    /**
     * Returns the column references within a node of the statement.
     *
     * @return list<ColumnReference>
     */
    public static function columnReferences(Statement $statement, Node $node): array
    {
        $span = $node->span();

        return $span === null ? [] : $statement->columnReferencesIn(new Span($span[0], $span[1]));
    }

    /**
     * Returns the refusal of a statement, carrying what MySQL reports for it.
     */
    public static function refusal(string $sql, string $reason, string $sqlState, int $code, string $message): InvalidStatementException
    {
        return new InvalidStatementException($sql, $reason, $message, new DatabaseError($sqlState, $code, $message));
    }
}
