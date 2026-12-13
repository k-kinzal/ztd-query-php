<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Catalog\CatalogEntry;
use SqlCatalog\Core\Catalog\EntryIdentity;
use SqlCatalog\Core\Catalog\Finding;
use SqlCatalog\Core\Catalog\FindingRule;
use SqlCatalog\Core\Catalog\ParameterSet;
use SqlCatalog\Core\Catalog\Placeholder;
use SqlCatalog\Core\Catalog\Resolution;
use SqlCatalog\Core\Catalog\ValueDomain;
use SqlCatalog\Core\Sql\PlaceholderRef;
use SqlCatalog\Core\Sql\PlaceholderScanner;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Sql\StatementKindReader;
use SqlCatalog\Core\Sql\TableReader;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Text\TextPattern;

/**
 * Turns the statements found while walking a file into catalog entries.
 *
 * @visibility root
 */
final class EntryFactory
{
    private StatementKindReader $kinds;

    private TableReader $tables;

    private PlaceholderScanner $placeholders;

    private EntryIdentity $identity;

    /**
     * Wires the factory to the readers that describe a statement.
     */
    public function __construct(
        ?StatementKindReader $kinds = null,
        ?TableReader $tables = null,
        ?PlaceholderScanner $placeholders = null,
        ?EntryIdentity $identity = null,
    ) {
        $this->kinds = $kinds ?? new StatementKindReader();
        $this->tables = $tables ?? new TableReader();
        $this->placeholders = $placeholders ?? new PlaceholderScanner();
        $this->identity = $identity ?? new EntryIdentity();
    }

    /**
     * The catalog entries the records describe, without the ones a better record supersedes.
     *
     * @param list<StatementRecord> $records
     * @return list<CatalogEntry>
     */
    public function build(array $records): array
    {
        $entries = [];
        $occurrences = [];
        foreach ($this->groupBySite($this->merge($records)) as $group) {
            $closed = true;
            foreach ($group as $record) {
                $closed = $closed && !$record->truncated && Resolution::of($record->pattern)->isClosed();
            }
            foreach ($group as $record) {
                $entry = $this->buildOne($record, count($group) > 1, $closed);
                $seen = $occurrences[$entry->id] ?? 0;
                $occurrences[$entry->id] = $seen + 1;
                $entries[] = $seen === 0 ? $entry : $this->renumber($entry, $record, $seen);
            }
        }

        return $entries;
    }

    /**
     * The same statement under an identifier that tells it apart from its twin.
     */
    public function renumber(CatalogEntry $entry, StatementRecord $record, int $occurrence): CatalogEntry
    {
        return new CatalogEntry(
            $this->identity->compute($record->site, $record->pattern, $occurrence),
            $entry->kind,
            $entry->pattern,
            $entry->tables,
            $entry->placeholders,
            $entry->site,
            $entry->findings,
            $entry->correlated,
            $entry->through,
            $entry->truncated,
            $entry->siteClosed,
            $entry->parameterSets,
        );
    }

    /**
     * The records with every reading of the same statement folded into one.
     *
     * @param list<StatementRecord> $records
     * @return list<StatementRecord>
     */
    public function merge(array $records): array
    {
        $merged = [];
        foreach ($records as $record) {
            $key = $record->key();
            $merged[$key] = isset($merged[$key]) ? $merged[$key]->absorb($record) : $record;
        }

        return array_values($merged);
    }

    /**
     * The records grouped by the call site they were read from, in the order the sites were first met.
     *
     * @param list<StatementRecord> $records
     * @return array<string, list<StatementRecord>>
     */
    public function groupBySite(array $records): array
    {
        $groups = [];
        foreach ($records as $record) {
            $groups[$record->siteKey][] = $record;
        }

        return $groups;
    }

    /**
     * The catalog entry one record describes.
     *
     * @param bool $alternatives Whether the call site produced more than one statement
     */
    public function buildOne(StatementRecord $record, bool $alternatives = false, bool $siteClosed = true): CatalogEntry
    {
        $pattern = $record->pattern;
        $references = $record->style === StatementRecord::STYLE_FORMAT ? $this->placeholders->scanFormat($pattern) : $this->placeholders->scan($pattern);

        return new CatalogEntry(
            $this->identity->compute($record->site, $pattern),
            $record->kind ?? $this->kinds->read($pattern),
            $pattern,
            $this->tables->read($pattern),
            $this->bindPlaceholders($references, $record),
            $record->site,
            $this->findings($pattern, $record, count($references), $alternatives),
            !$record->combined,
            $record->through,
            $record->truncated,
            $siteClosed,
            $this->parameterSets($references, $record),
        );
    }

    /**
     * Each placeholder with every value any execution binds to it.
     *
     * @param list<PlaceholderRef> $references
     * @return list<Placeholder>
     */
    public function bindPlaceholders(array $references, StatementRecord $record): array
    {
        $bound = [];
        $index = 0;
        foreach ($references as $reference) {
            $value = null;
            foreach ($record->bindings as $set) {
                $one = $set->value($reference->name, $reference->isPositional() ? $index : $reference->position);
                $value = $one === null ? $value : ($value === null ? $one : $value->union($one));
            }
            $index += $reference->isPositional() ? 1 : 0;
            $bound[] = new Placeholder($reference->token, $reference->position, $reference->name, $value === null ? null : ValueDomain::fromDomain($value));
        }

        return $bound;
    }

    /**
     * The values each execution sends, one per placeholder.
     *
     * @param list<PlaceholderRef> $references
     * @return list<ParameterSet>
     */
    public function parameterSets(array $references, StatementRecord $record): array
    {
        $sets = [];
        foreach ($record->bindings as $set) {
            $values = [];
            $index = 0;
            foreach ($references as $reference) {
                $value = $set->value($reference->name, $reference->isPositional() ? $index++ : $reference->position);
                $values[] = $value === null ? null : ValueDomain::fromDomain($value);
            }
            $sets[] = new ParameterSet($values, $set->complete, max(0, $set->count() - count($references)));
        }

        return $sets;
    }

    /**
     * What is worth reporting about a statement.
     *
     * @param int $placeholders How many placeholders the statement has
     * @param bool $alternatives Whether the call site produced more than one statement
     * @return list<Finding>
     */
    public function findings(
        TextPattern $pattern,
        StatementRecord $record,
        int $placeholders,
        bool $alternatives = false,
    ): array {
        $findings = [];
        $holes = $pattern->holes();
        $resolution = Resolution::of($pattern);

        if ($holes !== [] && $resolution !== Resolution::NotAnalyzed && $this->kinds->read($pattern) === StatementKind::Unknown) {
            $findings[] = Finding::of(FindingRule::UnresolvedSql, 'The statement text did not resolve far enough to read what it does.');
        }
        if ($holes !== [] && $resolution->wasRead()) {
            $findings[] = Finding::of(
                FindingRule::DynamicSql,
                sprintf('%d value(s) are spliced into the statement text rather than bound.', count($holes)),
            );
        }
        foreach ($holes as $hole) {
            if ($hole->origin === Origin::External) {
                $findings[] = Finding::of(
                    FindingRule::ExternalInput,
                    sprintf('A value from %s reaches the statement text.', $hole->origin->describe()),
                );
                break;
            }
        }

        if ($resolution === Resolution::Incomplete) {
            $findings[] = Finding::of(
                FindingRule::AnalysisIncomplete,
                'The search stopped at a cycle or a budget, so the statements here may not be all of them.',
            );
        }
        if ($resolution === Resolution::NotAnalyzed) {
            $findings[] = Finding::of(FindingRule::CallNotAnalyzed, $this->notAnalyzedReason($record));
        }
        if ($record->truncated && $resolution !== Resolution::Incomplete && $resolution !== Resolution::NotAnalyzed) {
            $findings[] = Finding::of(
                FindingRule::AnalysisIncomplete,
                'A limit on loop passes or on callers cut the search short, so the statements here may not be all of them.',
            );
        }

        $mismatch = $this->countMismatch($record, $placeholders);

        return $mismatch === null ? $findings : array_merge($findings, [$mismatch]);
    }

    /**
     * Why no statement was read from a call that is written the way a database call is.
     */
    public function notAnalyzedReason(StatementRecord $record): string
    {
        $quoted = $record->pattern->holes()[0]->expression ?? null;
        $call = $quoted === null ? 'The call' : '`' . $quoted . '`';

        return $record->site->sink === CallSite::UNMATCHED
            ? $call . ' is written the way a database call is written, but what it is called on could not be identified.'
            : $call . ' is a database call, but the analysis stopped before it read what the call is given.';
    }

    /**
     * The finding for a statement that binds a different number of values than it takes.
     *
     * Every execution whose values are all known must send one value per placeholder.
     *
     * @param int $placeholders How many placeholders the statement has
     */
    public function countMismatch(StatementRecord $record, int $placeholders): ?Finding
    {
        if (!$record->pattern->isExact()) {
            return null;
        }
        foreach ($record->bindings as $set) {
            if ($set->complete && $set->count() !== $placeholders && ($set->count() > 0 || $placeholders > 0)) {
                return Finding::of(
                    FindingRule::PlaceholderCountMismatch,
                    sprintf('The statement has %d placeholder(s) but %d value(s) are bound.', $placeholders, $set->count()),
                );
            }
        }

        return null;
    }
}
