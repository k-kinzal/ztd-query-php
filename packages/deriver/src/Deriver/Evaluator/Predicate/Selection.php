<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Predicate;

use Deriver\Deriver\Evaluator\Enumeration\Choices;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\Evidence\EvidenceKind;
use Deriver\Deriver\Evaluator\Expression\Origins;
use Deriver\Deriver\Evaluator\Expression\Storage;
use Deriver\Deriver\Evaluator\Scalar\Operations;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Search\Interruption;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;

/**
 * Relates repeated stable inputs and checks explicit branch implications.
 * @visibility parent
 */
final class Selection
{
    /**
     * Uses the same invocation context as the selected expression.
     */
    public function __construct(private readonly Evaluator $engine)
    {
    }

    /**
     * Correlates direct reads only where the formal cannot have a new local version.
     */
    public function key(Frame $frame, string $register): string
    {
        $site = $frame->identity . ':condition:' . $register;
        if (!$this->engine->context->configuration->correlatePredicates) {
            return $site;
        }
        $read = $frame->graph->definitions[$register] ?? null;
        $local = $frame->graph->definitions[$read->operands[0] ?? ''] ?? null;
        if ($read?->operation !== 'read' || $local?->operation !== 'local') {
            return $site;
        }
        foreach ($frame->graph->body->parameters as $parameter) {
            if ($parameter->name === $local->name && !$parameter->byReference && !$parameter->variadic
                && !(new Origins($this->engine))->dynamicSymbols($frame->graph)
                && !(new Storage($this->engine))->modified($frame, $local->name)) {
                return $frame->identity . ':input:' . $local->name;
            }
        }
        return $site;
    }

    /**
     * Only a definitely false implication makes a branch impossible.
     * A suspended dependency never justifies an exclusion.
     */
    public function refine(Term $predicate): Term
    {
        $context = $this->engine->context;
        if ($context->evaluators->refinements === []) {
            return $predicate;
        }
        return (new Choices($context->provenance))->map($predicate, static function (Term $leaf) use ($context): Term {
            if ((new Interruption())->reason($leaf) !== null) {
                return $leaf;
            }
            $truth = (new Operations())->truth($leaf);
            $allowed = [0 => $truth !== true, 1 => $truth !== false];
            $proof = $leaf;
            foreach ($context->evaluators->refinements as $provider) {
                foreach ([false, true] as $polarity) {
                    if (!$allowed[(int) $polarity]) {
                        continue;
                    }
                    $implied = $provider->refine($leaf, $polarity);
                    if ($implied !== null && (new Operations())->truth($implied) === false) {
                        $allowed[(int) $polarity] = false;
                        $context->evaluatorApplications++;
                        $proof = $context->provenance->wrap($proof, EvidenceKind::EvaluatorApplication, attributes: ['id' => $provider->id(), 'version' => $provider->version(), 'operation' => 'refinement', 'excluded' => $polarity]);
                    }
                }
            }
            if (!$allowed[0] && !$allowed[1]) {
                return new Term(TermKind::Choice);
            }
            if ($truth !== null || $allowed[0] && $allowed[1]) {
                return $proof;
            }
            return $context->provenance->operation(Term::constant($allowed[1]), [$proof], 'refinement');
        });
    }
}
