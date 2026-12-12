<?php

declare(strict_types=1);

namespace Fuzz\Target;

use function bin2hex;
use function count;

use Error;

use function serialize;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\StatementKind;

use function str_contains;
use function str_replace;
use function strlen;

use Throwable;

/**
 * Every generated table definition must declare one table, round-trip losslessly, validate column spans, and resolve in SELECT *.
 */
final class SchemaTarget
{
    public function __construct(private readonly Semantics $semantics, private readonly string $grammarVersion)
    {
    }

    /**
     * No generated input or semantic rejection is filtered out.
     */
    public function verify(string $sql, string $input): void
    {
        try {
            $statement = $this->semantics->inspect($sql, []);
            if ($statement->kind() !== StatementKind::CreateTable || count($statement->declarations()) !== 1) {
                throw new Error('A table definition must declare exactly one table; ' . count($statement->declarations()) . ' declared.');
            }
            $rendered = $statement->toString();
            if ($rendered !== $sql) {
                throw new Error("Lossless CST round-trip mismatch:\nExpected: {$sql}\nActual: {$rendered}");
            }
            $decl = $statement->declarations()[0];
            $length = strlen($sql);
            foreach ($decl->columns as $col) {
                if ($col->name === '' || $col->span->start < 0 || $col->span->end > $length) {
                    throw new Error("Invalid declared column '{$col->name}' span.");
                }
            }
            $again = $this->semantics->inspect($rendered, []);
            if (serialize($again) !== serialize($statement)) {
                throw new Error('The analysis of the rendered definition differs from the input.');
            }
            if ($again->toString() !== $rendered) {
                throw new Error('The rendering is not stable: ' . $again->toString());
            }
            if (count($again->declarations()) !== 1) {
                throw new Error('The rendered definition must declare exactly one table; ' . count($again->declarations()) . ' declared.');
            }
            if (serialize($again->declarations()[0]) !== serialize($decl)) {
                throw new Error('The table declared by the rendered definition differs from the table declared by the input.');
            }
            $dependent = $this->semantics->inspect($rendered, [$statement]);
            if (count($dependent->declarations()) !== 1) {
                throw new Error('A table definition analyzed with its own declaration in the context must still declare one table.');
            }
            if (serialize($dependent->declarations()[0]) !== serialize($decl)) {
                throw new Error('The declaration context changed the declared table.');
            }
            if ($decl->columns !== [] && $decl->name->schema === null && !str_contains($decl->name->name, "\0")) {
                $quoted = '`' . str_replace('`', '``', $decl->name->name) . '`';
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
