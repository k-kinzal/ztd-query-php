<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\ResultColumnOrigins;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\ResultColumnOrigin;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(ResultColumnOrigins::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(TableDeclarations::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(ResultColumnOrigin::class)]
final class ResultColumnOriginsTest extends TestCase
{
    /**
     * @param list<array{string, string, string}|null> $expected
     */
    #[TestWith(['SELECT * FROM users', [['app', 'users', 'id'], ['app', 'users', 'name']]])]
    #[TestWith(['SELECT u.name AS n, id + 1, COUNT(*) FROM users AS u GROUP BY u.id, u.name', [['app', 'users', 'name'], null, null]])]
    #[TestWith(['SELECT name FROM app.users WHERE id IN (SELECT id FROM users)', [['app', 'users', 'name']]])]
    #[TestWith(['SELECT a.id, b.id FROM users AS a LEFT JOIN users AS b ON b.id = a.id + 1', [['app', 'users', 'id'], null]])]
    #[TestWith(['SELECT id, 1 FROM physical', [null, null]])]
    public function testOfAnswersTheSessionTableColumnEachResultColumnReads(string $sql, array $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $analyzer = new MySqlStatementAnalyzer(null, null, 'app');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $origins = (new ResultColumnOrigins($registry, 'app'))->of($statement);

        self::assertSame($expected, array_map(static fn (?ResultColumnOrigin $origin): ?array => $origin === null ? null : [$origin->database, $origin->table, $origin->column], $origins));
    }

    #[TestWith(['WITH c AS (SELECT id FROM users) SELECT id FROM c'])]
    #[TestWith(['SELECT id FROM (SELECT id FROM users) AS d'])]
    #[TestWith(['SELECT id FROM users UNION SELECT id FROM users'])]
    public function testOfAnswersNoOriginsForAReadThroughADerivedTableACteOrASetOperation(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $analyzer = new MySqlStatementAnalyzer(null, null, 'app');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        self::assertSame([], (new ResultColumnOrigins($registry, 'app'))->of($statement));
    }
}
