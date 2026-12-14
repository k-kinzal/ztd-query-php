<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Extension\Model;

use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\MicroEvaluator;

/**
 * What an extension tells the deriver about the library calls it models, and how to compile what they record.
 *
 * @visibility public
 *
 * @example Merging two sets
 *     $set = (new \SqlCatalog\Core\Extension\Model\ModelSet())->merge(new \SqlCatalog\Core\Extension\Model\ModelSet(slots: [new \Deriver\Deriver\Evaluator\Call\State\StateSlot('app.state')]));
 *     count($set->slots) // => 1
 */
final class ModelSet
{
    /**
     * @param list<MicroEvaluator> $evaluators Replacements of calls that return a value without changing state
     * @param list<CallEvaluator> $calls Plans of calls that read or change object state
     * @param list<StateSlot> $slots The object state the plans keep
     * @param array<string, RecordCompilerInterface> $compilers The compilers of `model` records, by key
     * @param array<string, list<string>> $ancestors Classes outside the analyzed source that a class there extends, by class
     */
    public function __construct(
        public readonly array $evaluators = [],
        public readonly array $calls = [],
        public readonly array $slots = [],
        public readonly array $compilers = [],
        public readonly array $ancestors = [],
    ) {
    }

    /**
     * Both sets together.
     */
    public function merge(self $other): self
    {
        return new self(
            array_merge($this->evaluators, $other->evaluators),
            array_merge($this->calls, $other->calls),
            array_merge($this->slots, $other->slots),
            array_merge($this->compilers, $other->compilers),
            self::ancestorsOf($this->ancestors, $other->ancestors),
        );
    }

    /**
     * The ancestors both sets know of each class.
     *
     * @param array<string, list<string>> $left
     * @param array<string, list<string>> $right
     * @return array<string, list<string>>
     */
    public static function ancestorsOf(array $left, array $right): array
    {
        foreach ($right as $class => $ancestors) {
            $left[$class] = array_values(array_unique(array_merge($left[$class] ?? [], $ancestors)));
        }

        return $left;
    }
}
