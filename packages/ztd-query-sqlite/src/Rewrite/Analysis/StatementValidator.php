<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Analysis;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;

/**
 * Rejects a statement the database would reject against the relations the session holds.
 *
 * The database never sees a simulated write, so the errors it would raise are raised here, from the first error
 * the analysis reports, in the order SQLite checks them. A read reaches the database, which raises its own errors;
 * only a table the session does not know is reported for it, under the unknown-schema policy.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class StatementValidator
{
    /**
     * Rejects a read naming a table the session does not know.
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
     * Rejects a simulated write or schema change at the first error the database would raise.
     *
     * @throws UnknownSchemaException When the first error is a table the session does not hold.
     * @throws InvalidStatementException When the first error is any other.
     */
    public function assertValid(Statement $statement, string $sql): void
    {
        $error = $this->errors($statement)[0] ?? null;
        if ($error === null) {
            return;
        }
        if ($error->code === DiagnosticCode::UnknownTable) {
            throw new UnknownSchemaException($sql, $this->missingTable($statement), 'table');
        }

        throw new InvalidStatementException($sql, $error->code->value, $error->message);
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
     * Returns the name of the first table reference that resolves to no relation.
     */
    public function missingTable(Statement $statement): string
    {
        foreach ($statement->tableReferences() as $reference) {
            if ($reference->resolution === TableResolutionKind::Missing) {
                return $reference->name->name;
            }
        }

        return '';
    }
}
