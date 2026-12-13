<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Search;

use Deriver\Deriver\Sources\SourceRef;

/**
 * A demanded definition before any of its operands or models are opened.
 * @visibility public
 * @example Recognizing an invocation
 *     $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 5);
 *     (new \Deriver\Deriver\Evaluator\Search\Dependency('f', 'source:f', $source, 'invoke', 'log', 8, 1))->name // => 'log'
 */
final class Dependency
{
    /**
     * The name is a static target when available, otherwise the operation spelling.
     */
    public function __construct(
        public readonly string $owner,
        public readonly string $context,
        public readonly SourceRef $source,
        public readonly string $operation,
        public readonly string $name,
        public readonly int $remainingDepth,
        public readonly int $workUnits,
    ) {
    }
}
