<?php

declare(strict_types=1);

namespace Bench;

use PhpBench\Attributes as Bench;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;

/**
 * Measures the analysis of MySQL statements with SQL Semantics.
 */
final class ParserBench
{
    private MySqlStatementAnalyzer $analyzer;

    private string $selectSql = 'SELECT u.id, u.name, o.status FROM users u JOIN orders o ON o.user_id = u.id WHERE u.id = 1';

    private string $insertSql = "INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'alice@example.com')";

    /**
     * Set Up for the supplied MySQL input.
     */
    public function setUp(): void
    {
        $this->analyzer = new MySqlStatementAnalyzer();
    }

    /**
     * Bench Analyze Select for the supplied MySQL input.
     */
    #[Bench\BeforeMethods('setUp')]
    #[Bench\Revs(2000)]
    public function benchAnalyzeSelect(): void
    {
        $this->analyzer->analyze($this->selectSql);
    }

    /**
     * Bench Analyze Insert for the supplied MySQL input.
     */
    #[Bench\BeforeMethods('setUp')]
    #[Bench\Revs(2000)]
    public function benchAnalyzeInsert(): void
    {
        $this->analyzer->analyze($this->insertSql);
    }
}
