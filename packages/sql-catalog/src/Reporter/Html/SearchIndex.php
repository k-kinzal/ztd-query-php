<?php

declare(strict_types=1);

namespace SqlCatalog\Reporter\Html;

use SqlCatalog\Core\Catalog\CatalogEntry;
use SqlCatalog\Core\Catalog\ParameterSet;

/**
 * The index the search box reads, written as a script beside the pages.
 *
 * Splitting a catalog across pages is what makes it readable and what makes a
 * statement hard to find, so the split comes with an index of every statement,
 * the values it is executed with, and the page it is on. The index is a script rather than data fetched at
 * runtime, so the report still works opened from a file. The report's own
 * script ranks it and hands each hit to doc-ui's search box to show.
 *
 * @visibility root
 */
final class SearchIndex
{
    /**
     * How much of a statement the index carries.
     */
    public const LENGTH = 240;

    private HtmlText $text;

    /**
     * Wires the index to the text rendering the entries are shortened with.
     */
    public function __construct(?HtmlText $text = null)
    {
        $this->text = $text ?? new HtmlText();
    }

    /**
     * The index as the script the pages load.
     */
    public function render(ReportSite $site): string
    {
        $entries = [];
        foreach ($site->index()->entries() as $entry) {
            $entries[] = $this->entryToArray($site, $entry);
        }
        $encoded = json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return 'window.__CATALOG_INDEX__ = ' . ($encoded === false ? '[]' : $encoded) . ";\n";
    }

    /**
     * One statement as the search reads it: the text, where it is issued, what it names, the values it is executed with, and where it is written up.
     *
     * The values are written the way the text report writes them, such as
     * `(int $id, 'active')`, so a search for a PHP variable or a literal finds
     * the statements it is sent with.
     *
     * @return array{q: string, w: string, f: string, t: string, v: string, u: string, k: string, r: string}
     */
    public function entryToArray(ReportSite $site, CatalogEntry $entry): array
    {
        return [
            'q' => $this->text->truncate((new SqlHighlighter())->plain($entry->parts()), self::LENGTH),
            'w' => $entry->site->display(),
            'f' => $entry->site->function,
            't' => implode(' ', $entry->tables),
            'v' => $this->text->truncate(implode(' ', array_map(static fn (ParameterSet $set): string => $set->display(), $entry->parameterSets)), self::LENGTH),
            'u' => $site->statementPage($entry->id),
            'k' => strtoupper($entry->kind->value),
            'r' => $entry->resolution()->value,
        ];
    }
}
