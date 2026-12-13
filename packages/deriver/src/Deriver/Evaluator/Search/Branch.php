<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Evidence\Node;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\SourceRef;

/**
 * One compatible alternative, before the next sibling is scheduled.
 * Values belong to the indicated local choice and may still undergo conversions.
 * @visibility public
 * @example Inspecting a return alternative
 *     $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 5);
 *     $branch = new \Deriver\Deriver\Evaluator\Search\Branch('return', 'f', 'source:f', $source, 0, 2, \Deriver\Deriver\Evaluator\Term::constant(1), [], null, 1);
 *     $branch->value->native() // => 1
 */
final class Branch
{
    /**
     * @param int $index Zero-based index of the branch in its group
     * @param int $count Number of available branches, including the current one
     * @param array<string, bool|string> $guard Compatible selections for the observed alternative
     */
    public function __construct(
        public readonly string $group,
        public readonly string $owner,
        public readonly string $context,
        public readonly SourceRef $source,
        public readonly int $index,
        public readonly int $count,
        public readonly Term $value,
        public readonly array $guard,
        public readonly ?Node $evidence,
        public readonly int $workUnits,
    ) {
    }
}
