<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use SqlCatalog\Core\Analysis\Term\Domains;
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Extension\Model\QueryOutput;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;

/**
 * Reads the statements a record stands for, each with the values sent with it.
 *
 * The statement text and the values are read from separate fields of the
 * record, so a value is never written into the text. A value a library formats
 * into the text, such as an argument of `wpdb::prepare()`, is read as a value
 * of the placeholder it fills.
 *
 * @visibility public
 *
 * @example Reading a statement and the values executed with it
 *     $prepared = \SqlCatalog\Core\Analysis\Record::term('statement', ['sink' => \Deriver\Deriver\Evaluator\Term::constant('pdo.prepare'), 'at' => \SqlCatalog\Core\Analysis\Record::at('a.php', 10, 2), 'sql' => \Deriver\Deriver\Evaluator\Term::constant('SELECT * FROM t WHERE id = ?')]);
 *     $record = \SqlCatalog\Core\Analysis\Record::term('execute', ['sink' => \Deriver\Deriver\Evaluator\Term::constant('pdo.statement.execute'), 'prepared' => $prepared, 'values' => \Deriver\Deriver\Evaluator\Term::fromNative([7])]);
 *     $reading = (new \SqlCatalog\Core\Analysis\RecordReader())->read($record)[0];
 *     [$reading->sql->patterns()[0]->display(), $reading->sink, $reading->at, $reading->bindings?->positional[0]->soleLiteral()?->value] // => ['SELECT * FROM t WHERE id = ?', 'pdo.prepare', ['a.php', 10, 2], 7]
 */
final class RecordReader
{
    /**
     * @param array<string, RecordCompilerInterface> $compilers The extension compilers, by model key
     */
    public function __construct(private readonly Domains $domains = new Domains(), private readonly array $compilers = [])
    {
    }

    /**
     * The statements a value stands for, or an empty list when it is not a record.
     *
     * @return list<Reading>
     */
    public function read(Term $term): array
    {
        return match (Record::kindOf($term)) {
            Record::STATEMENT => [$this->statement($this->sink($term), Record::field($term, 'sql'), Record::field($term, 'values'))],
            Record::EXECUTE => [$this->execute($term)],
            Record::MODEL => $this->model($term),
            default => [],
        };
    }

    /**
     * A statement sent with its text, and the values sent with it when there are any.
     *
     * @param array{string, int, int}|null $at Where the statement was prepared, when it was
     */
    public function statement(string $sink, ?Term $sql, ?Term $values, ?array $at = null): Reading
    {
        $composed = [];
        $text = $this->domains->text($sql ?? Term::constant(null), $composed);
        $bindings = $this->absent($values) ? null : $this->bindings($this->domains->domain($values ?? Term::constant(null)));
        if ($composed !== []) {
            return new Reading($sink, $text, new BindingSet(array_merge($composed, $bindings->positional ?? []), $bindings->named ?? [], $bindings->complete ?? true), StatementRecord::STYLE_FORMAT, $at);
        }

        return new Reading($sink, $text, $bindings, StatementRecord::STYLE_SQL, $at);
    }

    /**
     * A prepared statement run, read as the statement it was prepared from with the values of the run.
     *
     * The values passed to the run are used when there are any; otherwise
     * those bound before it.
     */
    public function execute(Term $record): Reading
    {
        $prepared = Record::field($record, 'prepared') ?? Term::constant(null);
        $values = Record::field($record, 'values');
        if ($this->absent($values)) {
            $values = Record::field($record, 'bound') ?? Term::array([]);
        }
        if (Record::kindOf($prepared) !== Record::STATEMENT) {
            return new Reading($this->sink($record), $this->domains->gap($prepared), $this->bindings($this->domains->domain($values ?? Term::array([]))));
        }

        return $this->statement($this->sink($prepared), Record::field($prepared, 'sql'), $values, Record::site($prepared));
    }

    /**
     * The statements an extension compiles from the payload of a record.
     *
     * @return list<Reading>
     */
    public function model(Term $record): array
    {
        $key = Record::field($record, 'model');
        $compiler = $key !== null && is_string($key->literal) ? $this->compilers[$key->literal] ?? null : null;
        $sink = $this->sink($record);
        if ($compiler === null) {
            return [new Reading($sink, Domain::unknown('No compiler is registered for this call'), null)];
        }
        $payload = $this->domains->domain(Record::field($record, 'payload') ?? Term::constant(null));

        return array_map(fn (QueryOutput $output): Reading => new Reading($sink, $output->sql, $this->bindings($output->bindings), StatementRecord::STYLE_SQL, null, $output->truncated, $output->combined), $compiler->statements($payload));
    }

    /**
     * The values of an array of bound values; integer keys in key order, others by name.
     */
    public function bindings(Domain $values): BindingSet
    {
        $array = $values->soleArray();
        if ($array === null) {
            return new BindingSet([], [], false);
        }
        $entries = array_map(static fn (ArrayEntry $entry): array => [$entry->scalarKey(), $entry->value], $array->entries);
        $numbered = array_filter($entries, static fn (array $entry): bool => is_int($entry[0]));
        if (count($numbered) === count($entries)) {
            usort($entries, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        }

        return BindingSet::fromEntries($entries, $array->complete);
    }

    /**
     * Whether no values are given: the field is missing or null.
     */
    public function absent(?Term $values): bool
    {
        return $values === null || ($values->kind === TermKind::Constant && $values->literal === null);
    }

    /**
     * The sink a record names.
     */
    public function sink(Term $record): string
    {
        $sink = Record::field($record, 'sink');

        return $sink !== null && is_string($sink->literal) ? $sink->literal : 'unknown';
    }
}
