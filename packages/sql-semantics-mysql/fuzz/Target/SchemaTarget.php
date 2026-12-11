<?php

declare(strict_types=1);

namespace Fuzz\Target;

use Error;

use function serialize;

use SqlSemantics\Platform\MySql\Semantics;
use Throwable;

/**
 * Every generated table definition must declare one table, round-trip losslessly, declare the same table from its rendering, and stay the same structure under any context.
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
            if (count($statement->declarations()) !== 1) {
                throw new Error('A table definition must declare exactly one table; ' . count($statement->declarations()) . ' declared.');
            }
            $rendered = $statement->toString();
            if ($rendered !== $sql) {
                throw new Error("Lossless CST round-trip mismatch:\nExpected: {$sql}\nActual: {$rendered}");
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
            if (serialize($again->declarations()[0]) !== serialize($statement->declarations()[0])) {
                throw new Error('The table declared by the rendered definition differs from the table declared by the input.');
            }
            $dependent = $this->semantics->inspect($rendered, [$statement]);
            if (count($dependent->declarations()) !== 1) {
                throw new Error('A table definition analyzed with its own declaration in the context must still declare one table.');
            }
            if (serialize($dependent->declarations()[0]) !== serialize($statement->declarations()[0])) {
                throw new Error('The declaration context changed the declared table.');
            }
        } catch (Throwable $error) {
            throw new Error("Schema property failed\nGrammar: {$this->grammarVersion}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}\n{$error->getMessage()}", 0, $error);
        }
    }
}
