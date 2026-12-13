<?php

declare(strict_types=1);

namespace Deriver\Deriver;

use Deriver\Deriver\Evaluator\Call\Provider\Provider;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Domain\AbstractDomain;
use Deriver\Deriver\Evaluator\Intrinsic\PureIntrinsic;

/**
 * Trusted contracts installed together in a Deriver configuration.
 * @visibility public
 * @example Registering symbolic environment values
 *     $models = new \Deriver\Deriver\Contributions(environment: ['ID' => \Deriver\Deriver\Evaluator\Term::parameter('id')]);
 *     count($models->environment) // => 1
 */
final class Contributions
{
    /**
     * @param list<Evaluator\Call\CallEvaluator> $evaluators Trusted call evaluators
     * @param list<Provider> $providers Captured analysis and dispatch contracts
     * @param list<AbstractDomain> $domains Registered abstract lattices
     * @param list<PureIntrinsic> $intrinsics Pure domain-specific operations
     * @param list<StateSlot> $stateSlots Abstract state initialization and lifecycle contracts
     * @param array<string, Evaluator\Term> $environment Symbolic input values
     * @param string $configuration Digest of external binding facts and other model settings
     */
    public function __construct(
        public readonly array $evaluators = [],
        public readonly array $providers = [],
        public readonly array $domains = [],
        public readonly array $intrinsics = [],
        public readonly array $stateSlots = [],
        public readonly array $environment = [],
        public readonly string $configuration = '',
    ) {
    }
}
