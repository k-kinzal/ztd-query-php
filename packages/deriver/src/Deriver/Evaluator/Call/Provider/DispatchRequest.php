<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call\Provider;

use Closure;
use Deriver\Deriver\Evaluator\Declaration\DeclarationLookup;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\SourceRef;
use Deriver\Exception\EvaluationContractException;

/**
 * Evaluated receiver and method metadata supplied to a trusted dispatch provider.
 * @visibility public
 * @example A dispatch decision keeps its completeness explicit
 *     (new \Deriver\Deriver\Evaluator\Call\Provider\DispatchDecision())->exhaustive // => false
 */
final class DispatchRequest
{
    /**
     * @var array<int|string, Term> Arguments opened by this provider only
     */
    private array $inputs = [];

    /**
     * @param Term $receiver Evaluated receiver
     * @param string $method Known method name
     * @param bool $static Whether this is a static call
     * @param SourceRef $source Call-site provenance
     * @param TargetProfile $target Semantic target
     * @param string $owner Lexical caller
     * @param string $entry Outermost bound caller
     * @param string $context Identity of this invocation frame
     * @param list<int|string> $arguments Argument positions or supplied names in written order
     * @param (Closure(int|string): Term)|null $input Lazy access to one actual argument
     */
    public function __construct(
        public readonly Term $receiver,
        public readonly string $method,
        public readonly bool $static,
        public readonly SourceRef $source,
        public readonly TargetProfile $target,
        public readonly string $owner = '',
        public readonly string $entry = '',
        public readonly string $context = '',
        public readonly ?DeclarationLookup $declarations = null,
        public readonly array $arguments = [],
        private readonly ?Closure $input = null,
    ) {
    }

    /**
     * Opens a dependency through the current traversal.
     * @throws EvaluationContractException If argument demand is unavailable
     */
    public function input(int|string $key): Term
    {
        if ($this->input === null) {
            throw new EvaluationContractException('This dispatch request has no argument bindings.');
        }
        return $this->inputs[$key] ??= ($this->input)($key);
    }

    /**
     * @return array<int|string, Term> Inputs demanded by this dispatch attempt
     */
    public function inputs(): array
    {
        return $this->inputs;
    }
}
