<?php

declare(strict_types=1);

namespace Bench;

use PhpBench\Attributes as Bench;
use SqlFixture\Platform\MySql\MySqlSchemaParser;
use SqlFixture\Platform\PostgreSql\PostgreSqlSchemaParser;
use SqlFixture\Platform\Sqlite\SqliteSchemaParser;

/**
 * Measures uncached schema parsing with equivalent declarations in each dialect.
 *
 * Each parser is created once, as a provider creates it, so a revolution measures parsing a statement and not
 * loading the grammar of the release. Every dialect analyzes the statement with SQL Semantics, which takes about
 * a millisecond, so a thousand revolutions give a stable mode and keep the run short.
 */
#[Bench\Groups(['schema'])]
#[Bench\Revs(1000)]
#[Bench\BeforeMethods('setUp')]
final class SchemaParsingBench
{
    private MySqlSchemaParser $mySql;

    private PostgreSqlSchemaParser $postgreSql;

    private SqliteSchemaParser $sqlite;

    /**
     * Creates the parser of each dialect before the revolutions.
     */
    public function setUp(): void
    {
        $this->mySql = new MySqlSchemaParser();
        $this->postgreSql = new PostgreSqlSchemaParser();
        $this->sqlite = new SqliteSchemaParser();
    }

    /**
     * Parses MySQL DDL without a provider cache.
     */
    public function benchMySql(): void
    {
        $this->mySql->parse('CREATE TABLE items (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(80) NOT NULL, price DECIMAL(8, 2), active BOOLEAN DEFAULT TRUE)');
    }

    /**
     * Parses PostgreSQL DDL without a provider cache.
     */
    public function benchPostgreSql(): void
    {
        $this->postgreSql->parse('CREATE TABLE items (id SERIAL PRIMARY KEY, name VARCHAR(80) NOT NULL, price NUMERIC(8, 2), active BOOLEAN DEFAULT TRUE)');
    }

    /**
     * Parses SQLite DDL without a provider cache.
     */
    public function benchSqlite(): void
    {
        $this->sqlite->parse('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(80) NOT NULL, price DECIMAL(8, 2), active BOOLEAN DEFAULT TRUE)');
    }
}
