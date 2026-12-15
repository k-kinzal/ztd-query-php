<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Analysis;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\IndexMutationResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Refuses an `INDEXED BY` hint that names no index of the table it follows, as SQLite does: `no such index: <name>`.
 *
 * The hint is dropped from the statement ZTD runs, because the shadow of a table has no index, so ZTD checks the
 * name itself against the indexes the session knows. The indexes SQLite creates for PRIMARY KEY and UNIQUE
 * constraints (`sqlite_autoindex_...`) are not among them, so a hint naming one is refused as well.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class IndexHints
{
    /**
     * Binds the virtual schema.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
    ) {
    }

    /**
     * Refuses the statement when an `INDEXED BY` hint on a table the session holds names no index of that table.
     *
     * @throws InvalidStatementException
     */
    public function assertKnown(Statement $statement, string $sql): void
    {
        $tokens = new StatementTokens($statement);
        foreach ($tokens->nodes('indexed_by') as $hint) {
            $words = $hint->tokens();
            $name = $words[count($words) - 1] ?? null;
            if ($name === null || strcasecmp($words[0]->text, 'INDEXED') !== 0) {
                continue;
            }
            $span = StatementTokens::span($hint);
            $hinted = null;
            foreach ($statement->tableReferences() as $reference) {
                if ($reference->span->end <= $span->start && ($hinted === null || $reference->span->end > $hinted->span->end)) {
                    $hinted = $reference;
                }
            }
            if ($hinted === null || $hinted->resolution !== TableResolutionKind::Declared) {
                continue;
            }
            $definition = $this->registry->get((new MutationTableLookup($this->registry))->tableName($hinted->name->name));
            $indexName = TokenDecoder::name($name);
            if ($definition !== null && $definition->index($indexName) === null) {
                throw IndexMutationResolver::refusal($sql, 'unknown_index', "no such index: {$indexName}");
            }
        }
    }
}
