<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Shadow;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;

/**
 * Evaluates full-text matches over shadow rows, which no FULLTEXT index covers.
 *
 * MySQL answers `MATCH (columns) AGAINST (query)` only through a FULLTEXT index, and a CTE has none. Each match is
 * therefore read as whether the trimmed query occurs, case-insensitively, in the columns joined by spaces: 1.0
 * when it does, 0.0 when it does not. This is an approximation: relevance ranking, stopwords, the minimum word
 * length and the boolean and query-expansion modes are not modelled.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class FullTextMatches
{
    /**
     * Returns the edits that evaluate each full-text match of the statement over the rows it reads.
     *
     * @return list<array{Span, string}>
     */
    public function edits(SourceText $source, StatementTokens $tokens): array
    {
        $edits = [];
        foreach ($tokens->nodes('simple_expr') as $expression) {
            $edit = $this->edit($expression, $source);
            if ($edit !== null) {
                $edits[] = $edit;
            }
        }
        return $edits;
    }

    /**
     * Returns the edit of one expression when it is a full-text match.
     *
     * @return array{Span, string}|null
     */
    public function edit(Node $expression, SourceText $source): ?array
    {
        $children = StatementTokens::children($expression);
        $first = $children[0] ?? null;
        $columns = $children[1] ?? null;
        $query = $children[4] ?? null;
        if (!$first instanceof Token || $first->name !== 'MATCH' || !$columns instanceof Node || $query === null) {
            return null;
        }
        $document = [];
        foreach ($columns->find('simple_ident') as $column) {
            $document[] = 'COALESCE(CAST((' . $source->slice(StatementTokens::span($column)) . ") AS CHAR), '')";
        }
        $needle = 'LOWER(NULLIF(TRIM(CAST((' . $source->slice(StatementTokens::span($query)) . ") AS CHAR)), ''))";
        $haystack = "LOWER(CONCAT_WS(' ', " . implode(', ', $document) . '))';
        return [
            StatementTokens::span($expression),
            "(CASE WHEN LOCATE($needle, $haystack) > 0 THEN 1.0 ELSE 0.0 END)",
        ];
    }
}
