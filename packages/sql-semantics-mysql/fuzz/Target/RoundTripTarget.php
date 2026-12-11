<?php

declare(strict_types=1);

namespace Fuzz\Target;

use Error;

use function serialize;

use SqlSemantics\Platform\MySql\Semantics;
use Throwable;

/**
 * Every generated statement must be analyzed into an immutable CST-anchored statement whose lossless rendering analyzes identically.
 */
final class RoundTripTarget
{
    public function __construct(private readonly Semantics $semantics, private readonly string $grammarVersion)
    {
    }

    /**
     * Records rejections, implementation gaps, invariant violations and structural differences as fuzz findings.
     */
    public function verify(string $sql, string $input): void
    {
        $context = "Grammar: {$this->grammarVersion}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}";
        if ($sql === '') {
            throw new Error("Statement generation returned an empty string\n{$context}");
        }
        $rendered = null;
        try {
            $statement = $this->semantics->inspect($sql);
            $rendered = $statement->toString();
            if ($rendered !== $sql) {
                throw new Error("Lossless CST round-trip mismatch:\nExpected: {$sql}\nActual: {$rendered}");
            }
            $again = $this->semantics->inspect($rendered);
            if (serialize($again) !== serialize($statement)) {
                throw new Error('The semantic analysis of the rendered SQL differs from the input.');
            }
            if ($again->toString() !== $rendered) {
                throw new Error('The rendering is not stable: ' . $again->toString());
            }
        } catch (Throwable $failure) {
            throw new Error("Semantic round trip failed\n{$context}\nRendered: {$rendered}\nError: {$failure->getMessage()}", 0, $failure);
        }
    }
}
