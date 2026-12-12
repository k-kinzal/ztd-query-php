<?php

declare(strict_types=1);

namespace Fuzz\Target;

use function bin2hex;
use function count;

use Error;

use function serialize;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\StatementKind;

use function str_contains;
use function str_replace;
use function strlen;

use Throwable;

/**
 * Every generated table definition must declare one table, preserve exact SQL, validate column spans, and resolve in SELECT *.
 */
final class SchemaTarget
{
    /**
     * The refusal SQLite Semantics documents for a statement naming a table, view, index, common table expression or
     * column with a zero-length name: SQLite accepts it, the model cannot represent it, so it is not a finding.
     */
    public const ZERO_LENGTH_NAME = 'The semantic model cannot represent a table, view, index or column with a zero-length name.';

    /**
     * Creates a schema fuzz verification target for a SQLite grammar release.
     */
    public function __construct(private readonly Semantics $semantics, private readonly string $grammarVersion)
    {
    }

    /**
     * Verifies schema extraction stability, context independence, and downstream SELECT * binding for CREATE TABLE statements.
     */
    public function verify(string $sql, string $input): void
    {
        try {
            try {
                $statement = $this->semantics->inspect($sql, []);
            } catch (AnalysisException $refusal) {
                if ($refusal->getMessage() === self::ZERO_LENGTH_NAME) {
                    return;
                }

                throw $refusal;
            }
            if ($statement->kind() !== StatementKind::CreateTable || count($statement->declarations()) !== 1) {
                throw new Error('A table definition must declare exactly one table; ' . count($statement->declarations()) . ' declared.');
            }
            if ($statement->toString() !== $sql) {
                throw new Error('Lossless CST round-trip mismatch: ' . $statement->toString());
            }
            $decl = $statement->declarations()[0];
            $length = strlen($sql);
            foreach ($decl->columns as $col) {
                if ($col->name === '' || $col->span->start < 0 || $col->span->end > $length) {
                    throw new Error("Invalid declared column '{$col->name}' span.");
                }
            }
            $again = $this->semantics->inspect($statement->toString(), []);
            if (serialize($statement) !== serialize($again)) {
                throw new Error('Repeated schema analysis produced a different statement.');
            }
            $dependent = $this->semantics->inspect($sql, [$statement]);
            if (count($dependent->declarations()) !== 1) {
                throw new Error('A table definition analyzed with its own declaration in the context must still declare one table.');
            }
            if (serialize($decl) !== serialize($dependent->declarations()[0])) {
                throw new Error('The declaration context changed the declared table.');
            }
            if ($decl->columns !== [] && $decl->name->schema === null && !str_contains($decl->name->name, "\0")) {
                $quoted = '"' . str_replace('"', '""', $decl->name->name) . '"';
                $select = $this->semantics->inspect("SELECT * FROM {$quoted}", [$statement]);
                if ($select->tableReferences() === [] || $select->tableReferences()[0]->resolution !== TableResolutionKind::Declared) {
                    throw new Error("SELECT * FROM {$quoted} did not resolve declared table.");
                }
                if ($select->shape() === null || count($select->shape()->fields) !== count($decl->columns)) {
                    throw new Error("SELECT * FROM {$quoted} field count did not match declared columns.");
                }
            }
        } catch (Throwable $error) {
            throw new Error("Schema property failed\nGrammar: {$this->grammarVersion}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}\n{$error->getMessage()}", 0, $error);
        }
    }
}
