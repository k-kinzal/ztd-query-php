<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis\Term;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\ObjectTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Type\TypeShape;

/**
 * Reads a derived value as the catalog's value domain.
 *
 * Constants, arrays and concatenations keep their structure. A call the
 * deriver left unevaluated is evaluated here when a function model knows it,
 * such as `sprintf()` or `implode()`. Anything else becomes a gap that records
 * where it comes from. A choice left in the value, as happens when the
 * alternatives were not split, becomes a union.
 *
 * @visibility public
 *
 * @example Keeping the known part of a statement
 *     $id = new \Deriver\Deriver\Evaluator\Term(\Deriver\Deriver\Evaluator\TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'int']);
 *     $sql = new \Deriver\Deriver\Evaluator\Term(\Deriver\Deriver\Evaluator\TermKind::Concat, operands: [\Deriver\Deriver\Evaluator\Term::constant('SELECT * FROM t WHERE id = '), $id]);
 *     (new \SqlCatalog\Core\Analysis\Term\Domains())->domain($sql)->patterns()[0]->display() // => 'SELECT * FROM t WHERE id = {$}'
 */
final class Domains
{
    /**
     * Reads unevaluated calls with the given function models.
     */
    /**
     * @param int $passes How many passes of a loop the value it builds is listed for, beyond none
     */
    public function __construct(private readonly Registry $functions = new Registry(), private readonly Origins $origins = new Origins(), private readonly int $passes = 2)
    {
    }

    /**
     * The values a loop builds up, listed for zero passes of the loop and up to the pass limit.
     *
     * A recurrence holds the value before the loop and the value one pass
     * makes of the value before it, which it reads as a recursive term.
     */
    public function recurrence(Term $term): Domain
    {
        [$value, $step, $self] = array_values($term->operands) + [Term::constant(null), null, null];
        $domain = $this->domain($value);
        if ($step === null) {
            return $domain;
        }
        for ($pass = 0; $pass < $this->passes; $pass++) {
            $value = $this->substitute($step, $self?->literal, $value);
            $domain = $domain->union($this->domain($value));
        }

        return $domain;
    }

    /**
     * The term with the recursive term of a loop replaced by the value of the pass before.
     */
    public function substitute(Term $term, int|float|string|bool|null $self, Term $value): Term
    {
        if ($term->kind === TermKind::Recursive && $term->literal === $self) {
            return $value;
        }
        if ($term->operands === []) {
            return $term;
        }

        return new Term($term->kind, $term->literal, array_map(fn (Term $operand): Term => $this->substitute($operand, $self, $value), $term->operands), $term->attributes);
    }

    /**
     * The value domain of a derived value.
     */
    public function domain(Term $term): Domain
    {
        return match ($term->kind) {
            TermKind::Constant => Domain::literal($term->literal),
            TermKind::Array => Domain::of($this->array($term)),
            TermKind::ArraySet => $this->arraySet($term),
            TermKind::Concat => $this->concat($term->operands),
            TermKind::Cast => $this->cast($term),
            TermKind::TypeRefinement, TermKind::ArrayKey => isset($term->operands[0]) ? $this->domain($term->operands[0]) : $this->gap($term),
            TermKind::ArrayRead => $this->element($term),
            TermKind::Object => Domain::of($this->object($term)),
            TermKind::Choice, TermKind::Alternative => $this->union($term),
            TermKind::Recurrence => $this->recurrence($term),
            TermKind::ArrayMerge => $this->merge($term),
            TermKind::Call, TermKind::Operation, TermKind::Intrinsic => $this->call($term) ?? $this->gap($term),
            default => $this->gap($term),
        };
    }

    /**
     * The text of a statement, with the values a composing call formats into it collected separately.
     *
     * A composing call given one array formats the elements of the array, the
     * way `wpdb::prepare()` accepts its values either way. When that array is
     * not known, it is returned in `$unlisted`, and the values it holds are not
     * listed.
     *
     * @param list<Domain> $values The values met so far, in the order the text uses them
     * @param Domain|null $unlisted An array of values that is not known, met so far
     */
    public function text(Term $term, array &$values, ?Domain &$unlisted = null): Domain
    {
        if (Record::kindOf($term) === Record::COMPOSE) {
            $arguments = $this->list(Record::field($term, 'values'));
            $sole = count($arguments) === 1 ? $arguments[0]->soleArray() : null;
            if (count($arguments) === 1 && $sole === null && in_array('array', $arguments[0]->type()->names, true)) {
                $unlisted = $arguments[0];
                $arguments = [];
            }
            $values = array_merge($values, $sole === null ? $arguments : array_map(static fn (ArrayEntry $entry): Domain => $entry->value, $sole->entries));

            return $this->text(Record::field($term, 'sql') ?? Term::constant(''), $values, $unlisted);
        }
        if ($term->kind === TermKind::Concat) {
            $text = Domain::literal('');
            foreach ($term->operands as $operand) {
                $text = $text->concat($this->text($operand, $values, $unlisted));
            }

            return $text;
        }
        if ($term->kind === TermKind::Cast && $term->literal === 'string' && isset($term->operands[0])) {
            return $this->text($term->operands[0], $values, $unlisted);
        }

        return $this->domain($term);
    }

    /**
     * The elements of a list value, or one unknown element when the list is not known.
     *
     * @return list<Domain>
     */
    public function list(?Term $term): array
    {
        $array = $term === null ? null : $this->domain($term)->soleArray();

        return $array === null ? [] : array_map(static fn (ArrayEntry $entry): Domain => $entry->value, $array->entries);
    }

    /**
     * An array with its keys and values, open when more keys may exist.
     */
    public function array(Term $term): ArrayTerm
    {
        $entries = [];
        foreach ($term->operands as $key => $value) {
            $entries[] = new ArrayEntry(Domain::literal($key), $this->domain($value));
        }

        return new ArrayTerm($entries, ($term->attributes['open'] ?? false) === false);
    }

    /**
     * The array `array_merge()` returns: the elements of each array in turn, renumbered, with a later string key replacing an earlier one.
     *
     * Once an array that is not known is met, the elements after it are not
     * listed; what they can be is kept as the rest of the array.
     */
    public function merge(Term $term): Domain
    {
        $entries = [];
        $rest = null;
        foreach ($term->operands as $operand) {
            $domain = $this->domain($operand);
            $array = $domain->soleArray();
            if ($rest !== null || $array === null || !$array->complete) {
                $rest = $this->restOf($rest, $array, $domain);
                continue;
            }
            foreach ($array->entries as $entry) {
                $key = $entry->scalarKey();
                if (is_string($key)) {
                    $entries[$key] = new ArrayEntry($entry->key, $entry->value);
                    continue;
                }
                $entries[] = new ArrayEntry(null, $entry->value);
            }
        }

        return Domain::of(new ArrayTerm(array_values($entries), $rest === null, $rest));
    }

    /**
     * What the elements of an array that is not fully known add to the rest of a merged array.
     */
    public function restOf(?Domain $rest, ?ArrayTerm $array, Domain $domain): Domain
    {
        $more = $array === null ? $this->elementOf($domain) : ($array->anyValue(Origin::Unresolved) ?? $this->elementOf($domain));

        return $rest === null ? $more : $rest->union($more);
    }

    /**
     * One element of an array that is not known, written as an element of the expression it comes from.
     */
    public function elementOf(Domain $domain): Domain
    {
        $elements = null;
        foreach ($domain->terms as $value) {
            $element = Domain::opaque(TypeShape::unknown(), $value instanceof OpaqueTerm ? $value->origin : Origin::Unresolved, $value instanceof OpaqueTerm && $value->expression !== null ? $value->expression . '[…]' : null);
            $elements = $elements === null ? $element : $elements->union($element);
        }

        return $elements ?? Domain::unknown();
    }

    /**
     * The element an array read selects: every element when the key is not known, so each becomes its own statement.
     */
    public function element(Term $term): Domain
    {
        $array = $this->domain($term->operands[0] ?? Term::constant(null));
        $key = $this->domain($term->operands[1] ?? Term::constant(null));

        return $array->select($key, $this->origins->expression($term)) ?? $this->gap($term);
    }

    /**
     * An element written to an array, appended when the key is not given.
     */
    public function arraySet(Term $term): Domain
    {
        [$base, $key, $value] = array_values($term->operands) + [Term::array([]), new Term(TermKind::Append), Term::constant(null)];
        $domain = $this->domain($base);
        $array = $domain->soleArray();
        $entry = new ArrayEntry($key->kind === TermKind::Append ? null : $this->domain($key), $this->domain($value));
        if ($key->kind === TermKind::Append && ($array === null || !$array->complete)) {
            $rest = $array === null ? $this->elementOf($domain) : ($array->rest ?? $this->elementOf($domain));

            return Domain::of(new ArrayTerm($array === null ? [] : $array->entries, false, $rest->union($entry->value)));
        }
        if ($array === null) {
            return Domain::of(new ArrayTerm([$entry], false, $this->elementOf($domain)));
        }
        $entries = $array->entries;
        if ($key->kind === TermKind::Append) {
            $entries[] = new ArrayEntry(Domain::literal(count($array->positional())), $entry->value);

            return Domain::of(new ArrayTerm($entries, $array->complete));
        }
        $written = $entry->scalarKey();
        $kept = array_values(array_filter($entries, static fn (ArrayEntry $held): bool => $written === null || $held->scalarKey() !== $written));

        return Domain::of(new ArrayTerm([...$kept, $entry], $array->complete && $written !== null));
    }

    /**
     * The concatenation of the operands, in order.
     *
     * @param array<int|string, Term> $operands
     */
    public function concat(array $operands): Domain
    {
        $text = Domain::literal('');
        foreach ($operands as $operand) {
            $text = $text->concat($this->domain($operand));
        }

        return $text;
    }

    /**
     * A conversion, done here when the value is known.
     */
    public function cast(Term $term): Domain
    {
        $inner = $term->operands[0] ?? Term::constant(null);
        if ($term->literal === 'string') {
            return $this->domain($inner);
        }
        if ($inner->kind === TermKind::Constant && in_array($term->literal, ['int', 'float', 'bool'], true)) {
            return Domain::literal(match ($term->literal) {
                'int' => (int) $inner->literal,
                'float' => (float) $inner->literal,
                'bool' => (bool) $inner->literal,
            });
        }

        return $this->gap($term);
    }

    /**
     * An object, keeping its class and identity.
     */
    public function object(Term $term): ObjectTerm
    {
        $class = $term->attributes['class'] ?? $term->attributes['type'] ?? 'object';

        return new ObjectTerm(is_string($class) ? $class : 'object', identity: is_string($term->literal) ? $term->literal : null);
    }

    /**
     * Every alternative of a choice that was kept whole.
     */
    public function union(Term $term): Domain
    {
        $union = null;
        foreach ($term->kind === TermKind::Alternative ? [$term] : $term->operands as $option) {
            $value = $this->domain($option->kind === TermKind::Alternative ? ($option->operands[0] ?? Term::constant(null)) : $option);
            $union = $union === null ? $value : $union->union($value);
        }

        return $union ?? Domain::unknown();
    }

    /**
     * The value a function model gives an unevaluated call, or null when none knows it.
     */
    public function call(Term $term): ?Domain
    {
        $name = $this->origins->functionName($term);
        if ($name === '' || !$this->functions->supports($name)) {
            return null;
        }
        $arguments = array_map($this->domain(...), array_values($term->operands));
        if (strtolower($name) === 'sprintf' && $term->kind === TermKind::Operation && count($term->operands) === 2 && ($term->operands[1] ?? null)?->kind === TermKind::Array) {
            $arguments = array_merge([$arguments[0]], $this->list($term->operands[1]));
        }

        return $this->functions->evaluate($name, $arguments);
    }

    /**
     * A gap standing for a value that is not known, with where it comes from.
     */
    public function gap(Term $term): Domain
    {
        $type = $term->attributes['type'] ?? 'mixed';
        $type = TypeShape::of(explode('|', is_string($type) ? $type : 'mixed'));

        return Domain::of(new OpaqueTerm($type, $this->origins->origin($term), $this->origins->expression($term), $this->origins->variable($term)));
    }
}
