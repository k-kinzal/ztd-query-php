<?php

declare(strict_types=1);

namespace Fuzz\Target;

use function bin2hex;

use Error;

use function serialize;

use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\Span;
use SqlSemantics\Statement;

use function strlen;

use Throwable;

/**
 * Every generated statement must be analyzed cleanly, preserve exact SQL via the CST, produce valid spans, and be deterministic.
 */
final class RoundTripTarget
{
    /**
     * Creates a round-trip fuzz verification target for a PostgreSQL grammar release.
     */
    public function __construct(private readonly Semantics $semantics, private readonly string $grammarVersion)
    {
    }

    /**
     * Verifies CST losslessness, span validity, and analysis determinism as fuzz properties.
     */
    public function verify(string $sql, string $input): void
    {
        $context = "Grammar: {$this->grammarVersion}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}";
        if ($sql === '') {
            throw new Error("Statement generation returned an empty string\n{$context}");
        }
        try {
            $statement = $this->semantics->inspect($sql);
            if ($statement->toString() !== $sql) {
                throw new Error('Lossless CST round-trip mismatch: ' . $statement->toString());
            }
            $this->assertSpansValid($statement, strlen($sql));
            $again = $this->semantics->inspect($statement->toString());
            if ($again->toString() !== $sql) {
                throw new Error('Second parse CST round-trip mismatch: ' . $again->toString());
            }
            if (serialize($statement) !== serialize($again)) {
                throw new Error('Statement analysis is not deterministic across repeated analysis.');
            }
        } catch (Throwable $failure) {
            throw new Error("Semantic round trip failed\n{$context}\nError: {$failure->getMessage()}", 0, $failure);
        }
    }

    /**
     * Checks that every source span on a statement lies within `[0, $length]`.
     */
    public function assertSpansValid(Statement $statement, int $length): void
    {
        foreach ($statement->tableReferences() as $ref) {
            $this->assertSpan($ref->span, $length);
        }
        foreach ($statement->columnReferences() as $ref) {
            $this->assertSpan($ref->span, $length);
        }
        foreach ($statement->parameters() as $param) {
            $this->assertSpan($param->span, $length);
        }
        foreach ($statement->schemaEffects() as $effect) {
            $this->assertSpan($effect->span, $length);
        }
        foreach ($statement->diagnostics() as $diag) {
            if ($diag->span !== null) {
                $this->assertSpan($diag->span, $length);
            }
        }
    }

    /**
     * Checks a single span's byte offsets.
     */
    public function assertSpan(Span $span, int $length): void
    {
        if ($span->start < 0 || $span->end < $span->start || $span->end > $length) {
            throw new Error("Invalid span [{$span->start}, {$span->end}) for input length {$length}.");
        }
    }
}
