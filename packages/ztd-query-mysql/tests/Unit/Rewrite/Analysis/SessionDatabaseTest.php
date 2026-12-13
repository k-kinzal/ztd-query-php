<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeMySqlServer;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionDatabase;
use ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(SessionDatabase::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(MySqlSchemaReflector::class)]
#[UsesClass(MySqlColumnTypeMapper::class)]
#[UsesClass(MySqlQueryGuard::class)]
final class SessionDatabaseTest extends TestCase
{
    public function testFollowReadsAndWritesTheTablesOfTheDatabaseTheServerSwitchedTo(): void
    {
        $server = new FakeMySqlServer('a', ['a' => ['contacts'], 'b' => ['contacts', 'orders']]);
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $views = new ViewDefinitionSet();
        $database = new SessionDatabase($analyzer, $store, $registry, $views, new MySqlSchemaReflector($server, $analyzer));
        $store->set('contacts', [['id' => 1, 'name' => 'tenant-a']]);

        $server->database = 'b';
        $database->changed();
        $database->follow();

        self::assertSame('b', $analyzer->database());
        self::assertSame([], $store->get('contacts'));
        self::assertTrue($registry->has('orders'));
        $store->set('contacts', [['id' => 2, 'name' => 'tenant-b']]);

        $server->database = 'a';
        $database->changed();
        $database->follow();

        self::assertSame('a', $analyzer->database());
        self::assertSame([['id' => 1, 'name' => 'tenant-a']], $store->get('contacts'));
        self::assertNull($store->namespace());
    }

    public function testPendingAnswersWhetherTheDatabaseMayHaveChangedAndFollowKeepsItWhenTheServerDidNotSwitch(): void
    {
        $connection = new FakeMySqlServer('a', ['a' => ['contacts']]);
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $store = new ShadowStore();
        $database = new SessionDatabase($analyzer, $store, new TableDefinitionRegistry(), new ViewDefinitionSet(), new MySqlSchemaReflector($connection, $analyzer));
        $store->set('contacts', [['id' => 1]]);

        $database->changed();
        self::assertTrue($database->pending());
        $database->follow();

        self::assertFalse($database->pending());
        self::assertSame('a', $analyzer->database());
        self::assertSame([['id' => 1]], $store->get('contacts'));
    }

    public function testChangedMakesFollowAskTheServerWhichItDoesNotOtherwise(): void
    {
        $connection = self::createMock(ConnectionInterface::class);
        $connection->expects(self::never())->method('query');
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $database = new SessionDatabase($analyzer, new ShadowStore(), new TableDefinitionRegistry(), new ViewDefinitionSet(), new MySqlSchemaReflector($connection, $analyzer));

        $database->follow();

        self::assertSame('a', $analyzer->database());
    }

    public function testRanAsWrittenRecordsAChangeForUseAndNotForOtherStatements(): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $database = new SessionDatabase($analyzer, new ShadowStore(), new TableDefinitionRegistry(), new ViewDefinitionSet());
        $explain = $analyzer->analyze('EXPLAIN SELECT 1');
        $use = $analyzer->analyze('USE b');
        self::assertNotNull($explain);
        self::assertNotNull($use);

        $database->ranAsWritten($explain);
        $afterExplain = $database->pending();
        $database->ranAsWritten($use);

        self::assertFalse($afterExplain);
        self::assertTrue($database->pending());
    }

    public function testUseKeepsWhatTheSessionHoldsOfADatabaseItReturnsTo(): void
    {
        $connection = new FakeMySqlServer('b', ['b' => ['contacts']]);
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $registry = new TableDefinitionRegistry();
        $database = new SessionDatabase($analyzer, new ShadowStore(), $registry, new ViewDefinitionSet(), new MySqlSchemaReflector($connection, $analyzer));
        $database->use('b');
        $registry->markRemoved('contacts');
        $database->use('a');

        $database->use('b');

        self::assertFalse($registry->has('contacts'));
        self::assertTrue($registry->isRemoved('contacts'));
    }

    public function testAssertNoTableOfAnotherDatabaseRefusesATableTheSessionHoldsThere(): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $store = new ShadowStore();
        $database = new SessionDatabase($analyzer, $store, new TableDefinitionRegistry(), new ViewDefinitionSet());
        $store->set('contacts', [['id' => 1]]);
        $database->use('b');
        $statement = $analyzer->analyze('SELECT name FROM a.Contacts');
        self::assertNotNull($statement);

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Table a.Contacts of a database other than the current one');
        $database->assertNoTableOfAnotherDatabase($statement, 'SELECT name FROM a.Contacts');
    }

    public function testAssertNoTableOfAnotherDatabaseRefusesCreatingATableInAnotherDatabase(): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $database = new SessionDatabase($analyzer, new ShadowStore(), new TableDefinitionRegistry(), new ViewDefinitionSet());
        $statement = $analyzer->analyze('CREATE TABLE b.contacts (id INT)');
        self::assertNotNull($statement);

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Table b.contacts of a database other than the current one');
        $database->assertNoTableOfAnotherDatabase($statement, 'CREATE TABLE b.contacts (id INT)');
    }

    public function testAssertNoTableOfAnotherDatabaseAcceptsTablesTheSessionDoesNotHoldAndTablesOfTheCurrentDatabase(): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $store = new ShadowStore();
        $database = new SessionDatabase($analyzer, $store, new TableDefinitionRegistry(), new ViewDefinitionSet());
        $store->set('contacts', [['id' => 1]]);
        $statement = $analyzer->analyze('SELECT * FROM a.contacts JOIN b.contacts USING (id) JOIN c.orders USING (id)');
        self::assertNotNull($statement);

        $database->assertNoTableOfAnotherDatabase($statement, 'SELECT 1');

        $none = new MySqlStatementAnalyzer('8.0.44');
        $statement = $none->analyze('CREATE TABLE b.contacts (id INT)');
        self::assertNotNull($statement);
        (new SessionDatabase($none, new ShadowStore(), new TableDefinitionRegistry(), new ViewDefinitionSet()))->assertNoTableOfAnotherDatabase($statement, 'CREATE TABLE b.contacts (id INT)');
    }
}
