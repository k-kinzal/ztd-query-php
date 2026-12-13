<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call;

use Deriver\Deriver\Evaluator\Declaration\Signature;

/**
 * Stable evaluator identity, target symbol, version, and explicit precedence.
 *
 * @visibility public
 * @example Inspecting the contract
 *     (new \Deriver\Deriver\Evaluator\Call\CallDescriptor('example', '1', 'Example\\key'))->version // => '1'
 */
final class CallDescriptor
{
    /**
     * @param string $id Stable evaluator identifier
     * @param string $version Version of the model and its external facts
     * @param string $symbol Fully qualified function or method
     * @param Signature $signature Parameters used by the plan
     * @param int $priority Higher priority wins when several models match
     * @param list<string> $replaces Identifiers explicitly superseded by this model
     * @param bool $replaceSource Allow this model to replace an available source body
     * @param bool $useSourceSignature Bind the captured declaration's signature when present
     */
    public function __construct(
        public readonly string $id,
        public readonly string $version,
        public readonly string $symbol,
        public readonly Signature $signature = new Signature(),
        public readonly int $priority = 0,
        public readonly array $replaces = [],
        public readonly bool $replaceSource = false,
        public readonly bool $useSourceSignature = false,
    ) {
    }
}
