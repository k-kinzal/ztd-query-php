<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis\FunctionModel;

use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\MicroEvaluator;
use SqlCatalog\Core\Analysis\Term\Domains;

/**
 * Lets function models take precedence over what the deriver knows of a function.
 *
 * Where a model gives a value for the arguments of a call, the call is kept
 * whole in the derived value, to be read with the model when the statement is
 * read; where every model declines, the deriver evaluates the call itself,
 * from its source when there is one. A model therefore replaces a function the
 * analyzed source declares, and a PHP function the deriver models, such as
 * `array_fill()`.
 *
 * @visibility public
 *
 * @example One evaluator per modelled function
 *     $functions = new \SqlCatalog\Core\Analysis\FunctionModel\Registry();
 *     $functions->register('table_name', static fn (array $arguments): \SqlCatalog\Core\Evaluation\Domain => \SqlCatalog\Core\Evaluation\Domain::literal('users'));
 *     (new \SqlCatalog\Core\Analysis\FunctionModel\ModelEvaluators($functions))->evaluators()[0]->name // => 'table_name'
 */
final class ModelEvaluators
{
    /**
     * The reason a call kept for a function model carries.
     */
    public const REASON = 'FUNCTION_MODEL';

    /**
     * Uses the given models, reading arguments with a converter over the same models.
     */
    public function __construct(private readonly Registry $functions, private readonly ?Domains $domains = null)
    {
    }

    /**
     * An evaluator for every function that has a model.
     *
     * @return list<MicroEvaluator>
     */
    public function evaluators(): array
    {
        return array_map(
            fn (string $name): MicroEvaluator => new MicroEvaluator('sql-catalog.function.' . $name, '1', EvaluationOperation::Function, $name, fn (Evaluation $call): ?Term => $this->evaluate($name, $call)),
            $this->functions->names(),
        );
    }

    /**
     * The call kept whole when a model gives it a value, or null to let the deriver evaluate it.
     */
    public function evaluate(string $name, Evaluation $call): ?Term
    {
        if ($call->unpacked !== []) {
            return null;
        }
        $inputs = [];
        foreach ($call->arguments as $key) {
            $inputs[$key] = $call->input($key);
        }
        $domains = $this->domains ?? new Domains($this->functions);
        if ($this->functions->evaluate($name, array_values(array_map($domains->domain(...), $inputs))) === null) {
            return null;
        }

        return new Term(TermKind::Call, $name, $inputs, ['reason' => self::REASON]);
    }
}
