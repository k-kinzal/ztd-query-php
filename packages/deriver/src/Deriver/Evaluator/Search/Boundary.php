<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Search;

use Deriver\Deriver\Sources\SourceRef;

/**
 * A recorded consumer decision that curtailed exploration.
 * @visibility public
 * @example Locating a cut
 *     $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 5);
 *     (new \Deriver\Deriver\Evaluator\Search\Boundary(\Deriver\Deriver\Evaluator\Search\Decision::Cut, 'return', 'f', $source))->owner // => 'f'
 */
final class Boundary
{
    /**
     * Records where the policy acted and how many siblings were left unopened.
     */
    public function __construct(
        public readonly Decision $decision,
        public readonly string $group,
        public readonly string $owner,
        public readonly SourceRef $source,
        public readonly int $remaining = 0,
    ) {
    }
}
