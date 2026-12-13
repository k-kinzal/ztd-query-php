<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Expression;

use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\Evidence\EvidenceKind;
use Deriver\Deriver\Evaluator\Scalar\Operations;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Deriver\Lowerer\Graph\LiteralKind;

/**
 * Follows a requested field through a literal array's last explicit writes.
 * Dynamic keys, spreads and aliases keep ordinary array and storage semantics.
 * @visibility parent
 */
final class FieldSelection
{
    /**
     * Shares the query's definition cache, evidence and logical limits.
     */
    public function __construct(private readonly Evaluator $engine)
    {
    }

    /**
     * Returns null when the complete expression must be consulted.
     * @param list<int|string> $path Requested keys in outermost-first order
     */
    public function literal(Frame $frame, string $register, array $path, int $depth): ?Term
    {
        $context = $this->engine->context;
        if ($path === [] || isset($context->configuration->byOperation['constant'])) {
            return null;
        }
        $inspect = $context->controller->policy->before !== null;
        $steps = [];
        $definition = $frame->graph->definitions[$register] ?? null;
        if ($definition?->operation === 'argument' && ($definition->attributes['address'] ?? false) !== true) {
            if ($inspect) {
                $steps[] = $definition;
            }
            $definition = $frame->graph->definitions[$definition->operands[1]] ?? null;
        }
        $operations = new Operations();
        $wanted = $operations->arrayKey(Term::constant($path[0]))->literal;
        while ($definition?->operation === 'array-set') {
            if (($reason = $context->work()) !== null) {
                return $context->reference($frame, $register, $definition->source, reason: $reason, kind: TermKind::Deferred);
            }
            $key = $frame->graph->definitions[$definition->operands[1]] ?? null;
            if ($key?->operation !== 'constant' || $key->constant?->kind !== LiteralKind::Constant) {
                return null;
            }
            $normalized = $operations->arrayKey(Term::constant($key->constant->literal));
            if ($normalized->kind !== TermKind::Constant) {
                return null;
            }
            if ($inspect) {
                $steps[] = $definition;
                $steps[] = $key;
            }
            if ($normalized->literal === $wanted) {
                $cut = $this->intercept($frame, $steps, $depth);
                if ($cut !== null) {
                    return $cut;
                }
                $context->record($frame, $definition);
                $selected = $definition->operands[2];
                $tail = array_slice($path, 1);
                $value = $this->literal($frame, $selected, $tail, $depth) ?? $this->project($this->engine->value($frame, $selected, $depth), $tail);
                return $context->provenance->wrap($value, EvidenceKind::Operation, $definition->source, ['operation' => 'array-read', 'key' => $wanted, 'owner' => $frame->graph->body->symbol]);
            }
            $definition = $frame->graph->definitions[$definition->operands[0]] ?? null;
        }
        return null;
    }

    /**
     * Opens the path after identifying its literal key. A fallback uses the ordinary evaluator once.
     * @param list<Instruction> $steps Array writes and key definitions followed by this lookup
     */
    public function intercept(Frame $frame, array $steps, int $depth): ?Term
    {
        $context = $this->engine->context;
        foreach ($steps as $step) {
            $cut = $context->controller->before($context, $frame, $step, $depth);
            if ($cut !== null) {
                return $cut;
            }
        }
        return null;
    }

    /**
     * @param list<int|string> $path Ordered keys of the demanded field
     */
    public function project(Term $value, array $path): Term
    {
        foreach ($path as $key) {
            $value = $this->engine->operation('array-read', '', [$value, Term::constant($key)]);
        }
        return $value;
    }
}
