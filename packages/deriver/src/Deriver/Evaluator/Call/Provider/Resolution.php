<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call\Provider;

use Deriver\Deriver\Sources\SourceRef;

/**
 * One provider's dispatch decision in the scope where it applied.
 * @visibility public
 * @example Inspecting an open binding
 *     $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 5);
 *     (new \Deriver\Deriver\Evaluator\Call\Provider\Resolution('binding', '1', 'main', 'frame', $source, ['A::run'], false, []))->exhaustive // => false
 */
final class Resolution
{
    /**
     * @param list<string> $targets Applicable implementation symbols
     * @param list<string> $assumptions Conditions justifying this provider's world
     * @param list<int|string> $inputs Argument keys demanded by this provider
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $version,
        public readonly string $owner,
        public readonly string $context,
        public readonly SourceRef $source,
        public readonly array $targets,
        public readonly bool $exhaustive,
        public readonly array $assumptions,
        public readonly array $inputs = [],
    ) {
    }
}
