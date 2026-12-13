<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis\Term;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use WeakMap;

/**
 * Splits a derived value into its alternatives without pairing choices that cannot occur together.
 *
 * The deriver keeps a choice where a value depends on a branch, and labels each
 * alternative with the branch selections it needs. Two choices made by the
 * same condition carry the same label, so an alternative is kept only when its
 * labels agree with every choice already made. This is what keeps a statement
 * paired with the values chosen by the same branch.
 *
 * With `collapse`, a choice between plain values is kept whole instead of being
 * split, which bounds the number of alternatives at the cost of pairing.
 *
 * @visibility public
 *
 * @example Pairing two choices made by the same condition
 *     $flag = static fn (bool $on, string $value): \Deriver\Deriver\Evaluator\Term => new \Deriver\Deriver\Evaluator\Term(\Deriver\Deriver\Evaluator\TermKind::Alternative, operands: [\Deriver\Deriver\Evaluator\Term::constant($value)], attributes: ['guard:flag' => $on]);
 *     $choice = static fn (string $a, string $b): \Deriver\Deriver\Evaluator\Term => new \Deriver\Deriver\Evaluator\Term(\Deriver\Deriver\Evaluator\TermKind::Choice, operands: [$flag(true, $a), $flag(false, $b)]);
 *     $pair = \Deriver\Deriver\Evaluator\Term::array(['sql' => $choice('A', 'B'), 'value' => $choice('a', 'b')]);
 *     $rows = (new \SqlCatalog\Core\Analysis\Term\Alternatives())->expand($pair, [], 10);
 *     array_map(static fn (array $row): array => $row[1]->native(), $rows ?? []) // => [['sql' => 'A', 'value' => 'a'], ['sql' => 'B', 'value' => 'b']]
 */
final class Alternatives
{
    /**
     * @var WeakMap<Term, bool>
     */
    private WeakMap $plain;

    /**
     * Starts with no cached facts about terms.
     */
    public function __construct(private readonly bool $collapse = false)
    {
        $this->plain = new WeakMap();
    }

    /**
     * The alternatives of a value compatible with the given selections, or null when there are more than the limit.
     *
     * @param array<string, scalar|null> $guards The branch selections already made
     * @return list<array{array<string, scalar|null>, Term}>|null
     */
    public function expand(Term $term, array $guards, int $limit): ?array
    {
        if ($this->choiceFree($term)) {
            return [[$guards, $term]];
        }
        if ($term->kind === TermKind::Choice || $term->kind === TermKind::Alternative) {
            return $this->choose($term, $guards, $limit);
        }
        $rows = [[$guards, []]];
        foreach ($term->operands as $key => $operand) {
            $next = [];
            foreach ($rows as [$selected, $operands]) {
                $values = $this->expand($operand, $selected, $limit);
                if ($values === null) {
                    return null;
                }
                foreach ($values as [$merged, $value]) {
                    $next[] = [$merged, $operands + [$key => $value]];
                }
                if (count($next) > $limit) {
                    return null;
                }
            }
            $rows = $next;
        }

        return array_map(static fn (array $row): array => [$row[0], new Term($term->kind, $term->literal, $row[1], $term->attributes)], $rows);
    }

    /**
     * The alternatives of one choice whose selections agree with those already made.
     *
     * @param array<string, scalar|null> $guards
     * @return list<array{array<string, scalar|null>, Term}>|null
     */
    public function choose(Term $choice, array $guards, int $limit): ?array
    {
        $options = $choice->kind === TermKind::Alternative ? [$choice] : array_values($choice->operands);
        $rows = [];
        foreach ($options as $option) {
            $merged = $this->merge($guards, $option->kind === TermKind::Alternative ? self::guards($option) : []);
            $value = $option->kind === TermKind::Alternative ? ($option->operands[0] ?? Term::constant(null)) : $option;
            if ($merged === null) {
                continue;
            }
            $expanded = $this->expand($value, $merged, $limit);
            if ($expanded === null) {
                return null;
            }
            array_push($rows, ...$expanded);
            if (count($rows) > $limit) {
                return null;
            }
        }

        return $rows;
    }

    /**
     * The union of two selections, or null when they disagree.
     *
     * @param array<string, scalar|null> $left
     * @param array<string, scalar|null> $right
     * @return array<string, scalar|null>|null
     */
    public function merge(array $left, array $right): ?array
    {
        foreach ($right as $key => $value) {
            if (array_key_exists($key, $left) && $left[$key] !== $value) {
                return null;
            }
            $left[$key] = $value;
        }

        return $left;
    }

    /**
     * Whether a value has no choice left to split.
     */
    public function choiceFree(Term $term): bool
    {
        if (isset($this->plain[$term])) {
            return $this->plain[$term];
        }
        if ($term->kind === TermKind::Choice || $term->kind === TermKind::Alternative) {
            return $this->plain[$term] = $this->collapse && $this->scalarChoice($term);
        }
        $free = true;
        foreach ($term->operands as $operand) {
            $free = $free && $this->choiceFree($operand);
        }

        return $this->plain[$term] = $free;
    }

    /**
     * Whether every alternative of a choice is a value that is never read as structure.
     */
    public function scalarChoice(Term $choice): bool
    {
        foreach ($choice->operands as $option) {
            $value = $option->kind === TermKind::Alternative ? ($option->operands[0] ?? null) : $option;
            if ($value === null || in_array($value->kind, [TermKind::Array, TermKind::ArraySet, TermKind::Object, TermKind::Closure, TermKind::Callable], true)) {
                return false;
            }
            if (($value->kind === TermKind::Choice || $value->kind === TermKind::Alternative) && !$this->scalarChoice($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The branch selections an alternative needs, keyed without the `guard:` prefix.
     *
     * @return array<string, scalar|null>
     */
    public static function guards(Term $alternative): array
    {
        $guards = [];
        foreach ($alternative->attributes as $key => $value) {
            if (str_starts_with($key, 'guard:')) {
                $guards[substr($key, 6)] = $value;
            }
        }

        return $guards;
    }
}
