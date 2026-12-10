<?php

declare(strict_types=1);

namespace Fuzz\Target;

use function bin2hex;

use Error;

use function serialize;

use SqlSemantics\Overlay\Overlay;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Platform\PostgreSql\Semantics;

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
     * Verifies CST losslessness, span validity, and overlay determinism as fuzz properties.
     */
    public function verify(string $sql, string $input): void
    {
        $context = "Grammar: {$this->grammarVersion}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}";
        if ($sql === '') {
            throw new Error("Statement generation returned an empty string\n{$context}");
        }
        try {
            $operation = $this->semantics->inspect($sql);
            if ($operation->toString() !== $sql) {
                throw new Error('Lossless CST round-trip mismatch: ' . $operation->toString());
            }
            $this->assertSpansValid($operation->overlay, strlen($sql));
            $again = $this->semantics->inspect($operation->toString());
            if ($again->toString() !== $sql) {
                throw new Error('Second parse CST round-trip mismatch: ' . $again->toString());
            }
            if (serialize($operation->overlay) !== serialize($again->overlay)) {
                throw new Error('Semantic overlay is not deterministic across repeated analysis.');
            }
        } catch (Throwable $failure) {
            throw new Error("Semantic round trip failed\n{$context}\nError: {$failure->getMessage()}", 0, $failure);
        }
    }

    /**
     * Checks that every source span in an overlay lies within `[0, $length]`.
     */
    public function assertSpansValid(Overlay $overlay, int $length): void
    {
        foreach ($overlay->tableReferences as $ref) {
            $this->assertSpan($ref->span, $length);
        }
        foreach ($overlay->columnReferences as $ref) {
            $this->assertSpan($ref->span, $length);
        }
        foreach ($overlay->parameters as $param) {
            $this->assertSpan($param->span, $length);
        }
        foreach ($overlay->schemaEffects as $effect) {
            $this->assertSpan($effect->span, $length);
        }
        foreach ($overlay->diagnostics as $diag) {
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
