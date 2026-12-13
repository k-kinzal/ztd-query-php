<?php

declare(strict_types=1);

namespace SqlCatalog\Reporter\Html\Value;

use SqlCatalog\Core\Catalog\CatalogEntry;
use SqlCatalog\Core\Catalog\ParameterSet;
use SqlCatalog\Core\Catalog\Placeholder;
use SqlCatalog\Core\Catalog\ValueDomain;
use SqlCatalog\Reporter\Html\HtmlText;

/**
 * The values a statement is executed with, kept apart from its text.
 *
 * A statement's text is the same in every execution; what changes from one
 * to the next is the values bound to its placeholders. Each row of the table
 * is one way of executing the statement that the analysis found, with the
 * values sent together, so a value one branch chooses is never read as
 * paired with a value another branch chooses. A column is a placeholder.
 *
 * @visibility root
 */
final class ValueCandidates
{
    private HtmlText $text;

    /**
     * Wires the table to the text rendering it is written with.
     */
    public function __construct(?HtmlText $text = null)
    {
        $this->text = $text ?? new HtmlText();
    }

    /**
     * The section listing the value candidates, or nothing when none were found.
     */
    public function render(CatalogEntry $entry): string
    {
        if ($entry->parameterSets === []) {
            return '';
        }
        $columns = $this->columns($entry);
        $notes = $this->hasNotes($entry->parameterSets);
        $rows = '';
        foreach ($entry->parameterSets as $index => $set) {
            $rows .= $this->row($index + 1, $set, $columns, $notes);
        }

        return '<section><h2 id="value-candidates">Value candidates' . $this->text->count(count($entry->parameterSets)) . '</h2>'
            . '<p class="muted">The values sent together with this statement, one row per way of executing it that was found. '
            . 'The statement text above is the same in every row; only the values differ.</p>'
            . '<div class="table-wrap"><table><thead><tr>' . $this->header($entry, $columns, $notes) . '</tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div></section>';
    }

    /**
     * How many value columns the table needs: one per placeholder, or more when a set sends more.
     */
    public function columns(CatalogEntry $entry): int
    {
        $columns = count($entry->placeholders);
        foreach ($entry->parameterSets as $set) {
            $columns = max($columns, count($set->values));
        }

        return $columns;
    }

    /**
     * Whether any set needs a note: partly known, or sending more values than there are placeholders.
     *
     * @param list<ParameterSet> $sets
     */
    public function hasNotes(array $sets): bool
    {
        foreach ($sets as $set) {
            if (!$set->complete || $set->extra > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The header cells: a column per placeholder, named as it is written.
     */
    public function header(CatalogEntry $entry, int $columns, bool $notes): string
    {
        $written = '<th scope="col" class="tight">#</th>';
        for ($column = 0; $column < $columns; $column++) {
            $placeholder = $entry->placeholders[$column] ?? null;
            $written .= '<th scope="col">' . ($placeholder === null
                ? '<span class="none">value ' . ($column + 1) . '</span>'
                : $this->label($placeholder, $entry->placeholders)) . '</th>';
        }

        return $written . ($notes ? '<th scope="col">Notes</th>' : '');
    }

    /**
     * A placeholder as a column is headed, with its position when its token is not unique in the statement.
     *
     * @param list<Placeholder> $placeholders
     */
    public function label(Placeholder $placeholder, array $placeholders): string
    {
        $same = array_filter($placeholders, static fn (Placeholder $other): bool => $other->token === $placeholder->token);

        return '<code>' . $this->text->escape($placeholder->token) . '</code>'
            . (count($same) > 1 ? ' <span class="muted">' . ($placeholder->position + 1) . '</span>' : '');
    }

    /**
     * One set of values as a row.
     */
    public function row(int $number, ParameterSet $set, int $columns, bool $notes): string
    {
        $written = '<tr><td class="tight">' . $number . '</td>';
        for ($column = 0; $column < $columns; $column++) {
            $written .= '<td>' . (array_key_exists($column, $set->values) ? $this->cell($set->values[$column]) : '') . '</td>';
        }

        return $written . ($notes ? '<td>' . $this->notes($set) . '</td>' : '') . '</tr>';
    }

    /**
     * One value: the literals it can be, then what is left open and the PHP expression it is read from.
     */
    public function cell(?ValueDomain $value): string
    {
        if ($value === null) {
            return '<span class="none">nothing bound</span>';
        }
        $parts = [];
        foreach ($value->values as $literal) {
            $parts[] = '<code>' . $this->text->escape(is_string($literal) ? "'" . $literal . "'" : var_export($literal, true)) . '</code>';
        }
        if (!$value->exhaustive) {
            $parts[] = $this->open($value);
        }

        return implode(' <span class="muted">|</span> ', $parts);
    }

    /**
     * The part of a value that did not resolve: its type, the expressions it is read from, and where those come from.
     */
    public function open(ValueDomain $value): string
    {
        $expressions = array_map(fn (string $expression): string => '<code>' . $this->text->escape($expression) . '</code>', $value->expressions);

        return '<code>' . $this->text->escape($value->type) . '</code>'
            . ($expressions === [] ? '' : ' from ' . implode(', ', $expressions))
            . ($value->origins === [] ? '' : ' <span class="muted">' . $this->text->escape(implode(', ', $value->origins)) . '</span>');
    }

    /**
     * What a reader has to know about a set before trusting it as all the values sent.
     */
    public function notes(ParameterSet $set): string
    {
        $notes = '';
        if (!$set->complete) {
            $notes .= $this->text->chip('partly known', 'chip-sm tone-warn', 'The array of values was only partly known, so more values may be sent than are listed');
        }
        if ($set->extra > 0) {
            $notes .= $this->text->chip('+' . $set->extra . ' beyond the placeholders', 'chip-sm tone-warn', 'More values are sent than the statement has placeholders');
        }

        return $notes;
    }
}
