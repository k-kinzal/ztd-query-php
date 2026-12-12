<?php

declare(strict_types=1);

namespace Bench;

use LogicException;
use PhpBench\Attributes as Bench;
use ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Implements the Rewriter Bench contract for MySQL.
 */
final class RewriterBench
{
    private MySqlRewriter $rewriter;

    private string $selectSql = 'SELECT id, name, email FROM users WHERE id = 1';

    private string $insertSql = "INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'alice@example.com')";

    /**
     * Set Up for the supplied MySQL input.
     * @throws LogicException
     */
    public function setUp(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
        if ($definition === null) {
            throw new LogicException('Failed to parse benchmark schema.');
        }

        $registry = new TableDefinitionRegistry();
        $registry->register('users', $definition);

        $this->rewriter = new MySqlRewriter(new ShadowStore(), $registry);
    }

    /**
     * Bench Rewrite Select for the supplied MySQL input.
     */
    #[Bench\BeforeMethods('setUp')]
    #[Bench\Revs(1000)]
    public function benchRewriteSelect(): void
    {
        $this->rewriter->rewrite($this->selectSql);
    }

    /**
     * Bench Rewrite Insert for the supplied MySQL input.
     */
    #[Bench\BeforeMethods('setUp')]
    #[Bench\Revs(1000)]
    public function benchRewriteInsert(): void
    {
        $this->rewriter->rewrite($this->insertSql);
    }
}
