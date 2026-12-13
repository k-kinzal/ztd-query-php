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
    public function __construct(private readonly Registry $functions = new Registry(), private readonly Origins $origins = new Origins())
    {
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
            TermKind::TypeRefinement => isset($term->operands[0]) ? $this->domain($term->operands[0]) : $this->gap($term),
            TermKind::Object => Domain::of($this->object($term)),
            TermKind::Choice, TermKind::Alternative => $this->union($term),
            TermKind::Call, TermKind::Operation, TermKind::Intrinsic => $this->call($term) ?? $this->gap($term),
            default => $this->gap($term),
        };
    }

    /**
     * The text of a statement, with the values a composing call formats into it collected separately.
     *
     * @param list<Domain> $values The values met so far, in the order the text uses them
     */
    public function text(Term $term, array &$values): Domain
    {
        if (Record::kindOf($term) === Record::COMPOSE) {
            $values = array_merge($values, $this->list(Record::field($term, 'values')));

            return $this->text(Record::field($term, 'sql') ?? Term::constant(''), $values);
        }
        if ($term->kind === TermKind::Concat) {
            $text = Domain::literal('');
            foreach ($term->operands as $operand) {
                $text = $text->concat($this->text($operand, $values));
            }

            return $text;
        }
        if ($term->kind === TermKind::Cast && $term->literal === 'string' && isset($term->operands[0])) {
            return $this->text($term->operands[0], $values);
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
     * An element written to an array, appended when the key is not given.
     */
    public function arraySet(Term $term): Domain
    {
        [$base, $key, $value] = array_values($term->operands) + [Term::array([]), new Term(TermKind::Append), Term::constant(null)];
        $array = $this->domain($base)->soleArray();
        $entry = new ArrayEntry($key->kind === TermKind::Append ? null : $this->domain($key), $this->domain($value));
        if ($array === null) {
            return Domain::of(new ArrayTerm([$entry], false));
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
                default => (bool) $inner->literal,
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
        if (in_array($name, ['sprintf', 'vsprintf'], true) && $term->kind === TermKind::Operation && count($term->operands) === 2 && ($term->operands[1] ?? null)?->kind === TermKind::Array && $name === 'sprintf') {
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
