<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * ZTD's rule for refusing a statement it simulates.
 *
 * SQL Semantics reports what in a statement it cannot bind against the relations the session holds; it does not
 * say whether MySQL accepts the statement. That decision is ZTD's. A simulated write or schema change never
 * reaches MySQL, so nothing else would refuse it: when the analysis cannot bind such a statement against the
 * session's relations, ZTD refuses it, because MySQL holding the same tables could not bind it either.
 *
 * A read reaches MySQL, which decides for itself; only a table the session does not know is reported for it,
 * under the unknown-schema policy.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class StatementValidator
{
    /**
     * Rejects a read naming a table the session does not know.
     *
     * This is the only place a read is refused as an unknown table; a write or schema change is refused as one only
     * when it writes the table, by assertValid() or by the mutation resolvers.
     *
     * @throws UnknownSchemaException When the statement reads a table the session does not hold.
     */
    public function assertKnownTables(Statement $statement, string $sql): void
    {
        foreach ($this->errors($statement) as $error) {
            if ($error->code === DiagnosticCode::UnknownTable) {
                throw new UnknownSchemaException($sql, $this->missingTable($statement), 'table');
            }
        }
    }

    /**
     * Refuses an INSERT or REPLACE into a table the session does not know, unless ZTD can simulate it.
     *
     * Only a plain INSERT of listed columns from VALUES, into a table named without a database, is simulated into
     * such a table, from the columns it lists. Any other form needs the table's declaration, and a table of another
     * database cannot be held apart from the session's table of the same name; both are refused as unsupported.
     *
     * @throws UnsupportedSqlException When the statement inserts into an unknown table in any other form.
     */
    public function assertInsertable(Statement $statement, string $sql): void
    {
        foreach ($statement->writeClauses() as $clause) {
            if (!$clause instanceof InsertClause || $clause->target->resolution !== TableResolutionKind::Missing) {
                continue;
            }
            if ($clause->target->name->schema !== null || $clause->isReplace || $clause->ignore || $clause->upsert !== null || $clause->targetColumns === [] || $clause->sourceKind !== InsertSourceKind::Values) {
                throw new UnsupportedSqlException($sql, 'Cannot insert into a table the session does not know in this form');
            }
        }
    }

    /**
     * Refuses a simulated write or schema change at the first error the analysis reports.
     *
     * A table the session does not know is an error only when the statement updates, deletes from or changes it: as
     * before SQL Semantics read the statements, a write that only reads such a table is simulated, the unknown table
     * read as it is, and an INSERT into one is left to assertInsertable().
     *
     * Every kind of error is listed, so that a kind SQL Semantics adds is a decision ZTD has to make.
     *
     * @throws UnknownSchemaException When the statement writes a table the session does not hold.
     * @throws InvalidStatementException When the first error is any other.
     */
    public function assertValid(Statement $statement, string $sql): void
    {
        $target = $this->missingTable($statement, true);
        $errors = array_values(array_filter(
            $this->errors($statement),
            static fn (Diagnostic $error): bool => $error->code !== DiagnosticCode::UnknownTable || $target !== '',
        ));
        $error = $errors[0] ?? null;
        if ($error === null) {
            return;
        }

        throw match ($error->code) {
            DiagnosticCode::UnknownTable => new UnknownSchemaException($sql, $target, 'table'),
            DiagnosticCode::AmbiguousTable,
            DiagnosticCode::UnknownColumn,
            DiagnosticCode::AmbiguousColumn,
            DiagnosticCode::DuplicateColumn,
            DiagnosticCode::ColumnCountMismatch,
            DiagnosticCode::InvalidOrdinal,
            DiagnosticCode::DuplicateAlias,
            DiagnosticCode::GeneratedColumnWrite,
            DiagnosticCode::NonUpdatableTarget => new InvalidStatementException($sql, $error->code->value, $error->message),
        };
    }

    /**
     * Rejects a statement ZTD does not simulate when it names a table that does not exist.
     *
     * Such a statement is never passed to the database, so the unknown-schema policy does not apply to it.
     *
     * @throws InvalidStatementException When the statement names a table the session does not hold.
     */
    public function assertNoMissingTable(Statement $statement, string $sql): void
    {
        foreach ($this->errors($statement) as $error) {
            if ($error->code === DiagnosticCode::UnknownTable) {
                throw new InvalidStatementException($sql, $error->code->value, $error->message);
            }
        }
    }

    /**
     * Returns the error diagnostics in the order the analysis found them.
     *
     * @return list<Diagnostic>
     */
    public function errors(Statement $statement): array
    {
        return array_values(array_filter(
            $statement->diagnostics(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->severity === DiagnosticSeverity::Error,
        ));
    }

    /**
     * Returns the name of the first table reference that resolves to no relation, or of the first such table the
     * statement updates, deletes from or changes; the target of an INSERT is left to assertInsertable().
     */
    public function missingTable(Statement $statement, bool $writtenOnly = false): string
    {
        $inserted = [];
        foreach ($statement->writeClauses() as $clause) {
            if ($clause instanceof InsertClause) {
                $inserted[$clause->target->span->start] = true;
            }
        }
        foreach ($statement->tableReferences() as $reference) {
            if ($reference->resolution === TableResolutionKind::Missing && (!$writtenOnly || ($reference->writeTarget && !isset($inserted[$reference->span->start])))) {
                return $reference->name->name;
            }
        }

        return '';
    }
}
