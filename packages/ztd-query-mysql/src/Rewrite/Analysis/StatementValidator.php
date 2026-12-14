<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;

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
     * @param TokenDecoder $decoder Reads the names the statement's tokens stand for
     */
    public function __construct(private readonly TokenDecoder $decoder = new TokenDecoder())
    {
    }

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
     * Refuses an INSERT or REPLACE into a table the session does not know, under the unknown-schema policy.
     *
     * MySQL refuses an insert into a table that does not exist whatever its form, so ZTD never simulates one into a
     * table the session does not hold: with the policy to pass it through, MySQL refuses it itself. A session that
     * knows no relation holds no table at all, so there every insert is into a table it does not know.
     *
     * @param bool $knowsRelations Whether the session knows any relation, as {@see SessionCatalog::knowsRelations()} says
     *
     * @throws UnknownSchemaException When the statement inserts into an unknown table.
     */
    public function assertInsertable(Statement $statement, string $sql, bool $knowsRelations = true): void
    {
        foreach ($statement->writeClauses() as $clause) {
            if ($clause instanceof InsertClause && (!$knowsRelations || $clause->target->resolution === TableResolutionKind::Missing)) {
                throw new UnknownSchemaException($sql, $clause->target->name->name, 'table');
            }
        }
    }

    /**
     * Refuses a simulated write or schema change at the error MySQL raises first.
     *
     * MySQL checks a statement in three steps, and raises the first error of the first step that fails: it parses the
     * statement, where a table or alias named twice is refused; it opens the tables, where an unknown one is refused;
     * then it resolves the statement, where every other error is found. SQL Semantics reports the errors of a step in
     * the order MySQL meets them, so the first error of the earliest step is the one refused.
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
        usort($errors, static fn (Diagnostic $a, Diagnostic $b): int => self::step($a->code) <=> self::step($b->code));
        $error = $errors[0] ?? null;
        if ($error === null) {
            return;
        }

        throw match ($error->code) {
            DiagnosticCode::UnknownTable => new UnknownSchemaException($sql, $target, 'table'),
            DiagnosticCode::UnknownDeleteTarget => $this->unknownDeleteTarget($statement, $error, $sql),
            DiagnosticCode::AmbiguousTable,
            DiagnosticCode::UnknownColumn,
            DiagnosticCode::AmbiguousColumn,
            DiagnosticCode::DuplicateColumn,
            DiagnosticCode::ColumnCountMismatch,
            DiagnosticCode::InvalidOrdinal,
            DiagnosticCode::DuplicateAlias,
            DiagnosticCode::GeneratedColumnWrite,
            DiagnosticCode::NonUpdatableTarget,
            DiagnosticCode::InvalidRecursion => new InvalidStatementException($sql, $error->code->value, $error->message),
        };
    }

    /**
     * Answers the step of MySQL's checks that raises an error: 0 while parsing, 1 while opening the tables, 2 while
     * resolving the statement.
     */
    public static function step(DiagnosticCode $code): int
    {
        return match ($code) {
            DiagnosticCode::DuplicateAlias,
            DiagnosticCode::UnknownDeleteTarget => 0,
            DiagnosticCode::UnknownTable => 1,
            DiagnosticCode::AmbiguousTable,
            DiagnosticCode::UnknownColumn,
            DiagnosticCode::AmbiguousColumn,
            DiagnosticCode::DuplicateColumn,
            DiagnosticCode::ColumnCountMismatch,
            DiagnosticCode::InvalidOrdinal,
            DiagnosticCode::GeneratedColumnWrite,
            DiagnosticCode::NonUpdatableTarget,
            DiagnosticCode::InvalidRecursion => 2,
        };
    }

    /**
     * Refuses a multi-table DELETE whose target names no table of its FROM or USING clause, when MySQL raises that
     * error first.
     *
     * MySQL matches the targets with the tables the statement names while it parses the statement, before it opens
     * any table, so it refuses such a statement whether the tables exist or not, and whether the session knows them
     * or not.
     *
     * @throws InvalidStatementException When a target names no table of the statement.
     */
    public function assertDeleteTargets(Statement $statement, string $sql): void
    {
        $errors = $this->errors($statement);
        usort($errors, static fn (Diagnostic $a, Diagnostic $b): int => self::step($a->code) <=> self::step($b->code));
        $error = $errors[0] ?? null;
        if ($error !== null && $error->code === DiagnosticCode::UnknownDeleteTarget) {
            throw $this->unknownDeleteTarget($statement, $error, $sql);
        }
    }

    /**
     * Answers the refusal of a multi-table DELETE whose target names no table of its FROM or USING clause: MySQL's
     * ER_UNKNOWN_TABLE (1109, SQLSTATE 42S02), which names the target's table without its database.
     */
    public function unknownDeleteTarget(Statement $statement, Diagnostic $error, string $sql): InvalidStatementException
    {
        $name = '';
        foreach ($statement->tree()->find('table_ident_opt_wild') as $target) {
            if ($error->span === null || $target->span() !== [$error->span->start, $error->span->end]) {
                continue;
            }
            foreach ($target->children as $child) {
                $token = $child instanceof Node && $child->name === 'ident' ? $child->firstToken() : null;
                $name = $token === null ? $name : $this->decoder->name($token);
            }
        }

        return new InvalidStatementException($sql, $error->code->value, $error->message, new DatabaseError('42S02', 1109, sprintf("Unknown table '%s' in MULTI DELETE", $name)));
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
