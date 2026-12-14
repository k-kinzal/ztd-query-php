<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\StatementKind;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Rewrite\QueryKind;

/**
 * Decides which MySQL statements ZTD runs, and how.
 *
 * Queries read the shadow. INSERT, REPLACE, UPDATE, DELETE, TRUNCATE and LOAD DATA LOCAL change it, and CREATE,
 * ALTER and DROP TABLE change the session schema; none of them touches a physical table. SHOW, DESCRIBE and EXPLAIN
 * run as written: they read only the physical schema. A query that stores its result (`SELECT ... INTO`), an `EXPLAIN
 * ANALYZE` that would run a write, a LOAD DATA without LOCAL, which reads a file on the server, and every other
 * statement are refused.
 *
 * @visibility public
 * @example Classify statements
 *     $guard = new \ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard();
 *     $guard->classify('SELECT 1')?->name // => 'READ'
 *     $guard->classify('TRUNCATE TABLE users')?->name // => 'WRITE_SIMULATED'
 *     $guard->classify('SELECT 1 INTO @one') // => null
 *     $guard->classify("LOAD DATA INFILE '/tmp/users.tsv' INTO TABLE users") // => null
 */
final class MySqlQueryGuard
{
    private MySqlStatementAnalyzer $analyzer;

    /**
     * Reads statements with the given analyzer, or with a new one.
     */
    public function __construct(?MySqlStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new MySqlStatementAnalyzer();
    }

    /**
     * Returns how ZTD runs a statement, or null when it refuses it.
     */
    public function classify(string $sql): ?QueryKind
    {
        $statement = $this->analyzer->analyze($sql);
        return $statement === null ? null : $this->kindOf($statement);
    }

    /**
     * Returns how ZTD runs an analyzed statement, or null when it refuses it.
     */
    public function kindOf(Statement $statement): ?QueryKind
    {
        $root = self::root($statement)?->name;
        return match ($statement->kind()) {
            StatementKind::Select => $statement->tree()->find('into_clause') === [] ? QueryKind::READ : null,
            StatementKind::Explain => $this->explainsWrite($statement) ? null : QueryKind::READ,
            StatementKind::Admin => str_starts_with($root ?? '', 'show_') ? QueryKind::READ : null,
            StatementKind::Insert, StatementKind::Replace, StatementKind::Update, StatementKind::Delete => QueryKind::WRITE_SIMULATED,
            StatementKind::Session => $root === 'use' ? QueryKind::READ : null,
            StatementKind::Ddl => $root === 'truncate_stmt' ? QueryKind::WRITE_SIMULATED : null,
            StatementKind::ObjectCommand => $root === 'load_stmt' && $this->loadsClientFile($statement) ? QueryKind::WRITE_SIMULATED : null,
            StatementKind::CreateTable, StatementKind::DropTable, StatementKind::AlterTable => QueryKind::DDL_SIMULATED,
            StatementKind::Merge, StatementKind::CreateView, StatementKind::DropView, StatementKind::CreateIndex,
            StatementKind::DropIndex, StatementKind::Transaction, StatementKind::Script => null,
        };
    }

    /**
     * Answers whether the statement reads only the physical schema, or switches the current database, and so runs as
     * written.
     */
    public function runsAsWritten(Statement $statement): bool
    {
        return in_array($statement->kind(), [StatementKind::Explain, StatementKind::Admin], true) || $this->switchesDatabase($statement);
    }

    /**
     * Answers whether the statement is `USE`, which switches the session's current database.
     *
     * It runs as written: the server switches the database, or refuses a database it does not have.
     */
    public function switchesDatabase(Statement $statement): bool
    {
        return self::root($statement)?->name === 'use';
    }

    /**
     * Answers whether the statement is a LOAD DATA, which is read as the INSERT it amounts to, or refused.
     */
    public function loadsData(Statement $statement): bool
    {
        return self::root($statement)?->name === 'load_stmt';
    }

    /**
     * Answers whether a LOAD statement reads a file the client sends (`LOCAL`), rather than one on the server.
     *
     * Only a client's file can be read by a rewrite: the server reads its own file where `secure_file_priv` and the
     * `FILE` privilege allow it, and ZTD never sees that file.
     */
    public function loadsClientFile(Statement $statement): bool
    {
        foreach ($statement->tree()->find('opt_local') as $local) {
            if ($local->tokens() !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Throws when ZTD refuses the statement.
     *
     * @throws RuntimeException
     */
    public function assertAllowed(string $sql): void
    {
        if ($this->classify($sql) === null) {
            throw new RuntimeException('ZTD Write Protection: Unsupported or unsafe SQL statement.');
        }
    }

    /**
     * Answers whether an EXPLAIN ANALYZE runs a statement other than a query, which would write physical tables.
     */
    public function explainsWrite(Statement $statement): bool
    {
        foreach ($statement->tree()->find('explain_stmt') as $explain) {
            if ($explain->find('opt_explain_analyze') === [] && !$this->analyzes($explain)) {
                continue;
            }
            foreach ($explain->find('explainable_stmt') as $explained) {
                foreach ($explained->children as $inner) {
                    if ($inner instanceof Node && $inner->name !== 'opt_explain_for_schema' && $inner->name !== 'select_stmt') {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Answers whether an EXPLAIN names ANALYZE among its options.
     */
    public function analyzes(Node $explain): bool
    {
        foreach ($explain->tokens() as $token) {
            if ($token->name === 'ANALYZE_SYM') {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the node of the statement's own production, below the grammar's wrappers.
     */
    public static function root(Statement $statement): ?Node
    {
        $node = $statement->tree()->find('simple_statement')[0] ?? $statement->tree()->find('simple_statement_or_begin')[0] ?? null;
        while ($node instanceof Node && in_array($node->name, ['simple_statement', 'simple_statement_or_begin'], true)) {
            $child = $node->children[0] ?? null;
            $node = $child instanceof Node ? $child : null;
        }
        return $node;
    }
}
