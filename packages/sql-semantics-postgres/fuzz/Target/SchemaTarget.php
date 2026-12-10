<?php

declare(strict_types=1);

namespace Fuzz\Target;

use function bin2hex;
use function count;

use Error;

use function serialize;

use SqlSemantics\Platform\PostgreSql\Semantics;
use Throwable;

/**
 * Every generated table definition must declare one table, preserve exact SQL, and declare the same table under any context.
 */
final class SchemaTarget
{
    /**
     * Creates a schema fuzz verification target for a PostgreSQL grammar release.
     */
    public function __construct(private readonly Semantics $semantics, private readonly string $grammarVersion)
    {
    }

    /**
     * Verifies schema extraction stability and context independence for generated CREATE TABLE statements.
     */
    public function verify(string $sql, string $input): void
    {
        try {
            $operation = $this->semantics->inspect($sql, []);
            if (count($operation->declarations()) !== 1) {
                throw new Error('A table definition must declare exactly one table; ' . count($operation->declarations()) . ' declared.');
            }
            if ($operation->toString() !== $sql) {
                throw new Error('Lossless CST round-trip mismatch: ' . $operation->toString());
            }
            $again = $this->semantics->inspect($operation->toString(), []);
            if (serialize($operation->overlay) !== serialize($again->overlay)) {
                throw new Error('Repeated schema analysis produced a different overlay.');
            }
            $dependent = $this->semantics->inspect($sql, [$operation]);
            if (count($dependent->declarations()) !== 1) {
                throw new Error('A table definition analyzed with its own declaration in the context must still declare one table.');
            }
            if (serialize($operation->declarations()[0]) !== serialize($dependent->declarations()[0])) {
                throw new Error('The declaration context changed the declared table.');
            }
        } catch (Throwable $error) {
            throw new Error("Schema property failed\nGrammar: {$this->grammarVersion}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}\n{$error->getMessage()}", 0, $error);
        }
    }
}
