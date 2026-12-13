<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Evidence;

/**
 * Projects call and binding dependencies without inventing execution paths.
 * @visibility parent
 * @visibility Deriver\Deriver\Publication
 */
final class Contexts
{
    /**
     * @var array<string, Node>
     */
    private array $memo = [];

    /**
     * Projects the shared derivation graph to caller and binding relationships.
     *
     * The graph is walked with an explicit stack, so a long chain of evidence,
     * such as a deep recursion, does not exhaust the PHP call stack.
     */
    public function project(Node $node): Node
    {
        $stack = [$node];
        $expanded = [];
        while ($stack !== []) {
            $current = array_pop($stack);
            if (isset($this->memo[$current->id])) {
                continue;
            }
            if (!isset($expanded[$current->id])) {
                $expanded[$current->id] = true;
                $stack[] = $current;
                foreach (array_reverse($current->inputs) as $input) {
                    if (!isset($this->memo[$input->id])) {
                        $stack[] = $input;
                    }
                }
                continue;
            }
            $this->memo[$current->id] = $this->combine($current);
        }
        return $this->memo[$node->id];
    }

    /**
     * Projects one node whose inputs are already projected.
     */
    public function combine(Node $node): Node
    {
        $inputs = [];
        foreach ($node->inputs as $input) {
            $context = $this->memo[$input->id];
            if ($context->kind !== EvidenceKind::ContextAny || $node->kind === EvidenceKind::Choice) {
                $inputs[$context->id] = $context;
            }
        }
        if (in_array($node->kind, [EvidenceKind::Call, EvidenceKind::ArgumentBinding], true)) {
            return new Node(EvidenceKind::ContextCall, $inputs, $node->source, $node->attributes);
        }
        if ($inputs === []) {
            return new Node(EvidenceKind::ContextAny);
        }
        if (count($inputs) === 1) {
            return reset($inputs);
        }
        return new Node($node->kind === EvidenceKind::Choice ? EvidenceKind::ContextOr : EvidenceKind::ContextAnd, $inputs);
    }
}
