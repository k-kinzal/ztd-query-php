<?php

declare(strict_types=1);

namespace Tests\Unit;

use Fuzz\Target\BehaviorTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Connection\MySqlSessionSqlModeReflector;
use ZtdQuery\Platform\MySql\Connection\Result\MySqlResultColumnTypeResolver;
use ZtdQuery\Platform\MySql\MySqlPlatform;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\LoadDataStatement;
use ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard;
use ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector;
use ZtdQuery\Platform\MySql\Shadow\MySqlMutationResolver;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\MySqlLoadDataProjector::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Connection\Result\MySqlMysqliResultColumnTypeResolver::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Connection\Result\MySqlPdoResultColumnTypeResolver::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Transaction\MySqlTransactionStatementParser::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFile::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFormat::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\RecordParser::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\StatementRewriter::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\CastTypeResolver::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\ScalarExpression::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\StringCoercion::class)]
#[CoversClass(MySqlPlatform::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionDatabase::class)]
#[UsesClass(MySqlMutationResolver::class)]
#[UsesClass(MySqlCastRenderer::class)]
#[UsesClass(MySqlIdentifierQuoter::class)]
#[UsesClass(MySqlResultColumnTypeResolver::class)]
#[UsesClass(MySqlQueryGuard::class)]
#[UsesClass(MySqlRewriter::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(MySqlSchemaReflector::class)]
#[UsesClass(MySqlSessionSqlModeReflector::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\View\MySqlViewDefinitionParser::class)]
final class MySqlPlatformTest extends TestCase
{
    public function testReflectViewsRegistersReflectedViews(): void
    {
        $empty = self::createStub(StatementInterface::class);
        $empty->method('fetchAll')->willReturn([]);
        $views = self::createStub(StatementInterface::class);
        $views->method('fetchAll')->willReturn([['name' => 'active_users']]);
        $create = self::createStub(StatementInterface::class);
        $create->method('fetchAll')->willReturn([
            ['Create View' => 'CREATE VIEW active_users AS SELECT 1 AS id'],
        ]);
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturnCallback(
            static fn (string $sql): StatementInterface => match ($sql) {
                'SHOW TABLES' => $empty,
                "SHOW FULL TABLES WHERE Table_type = 'VIEW'" => $views,
                'SHOW CREATE VIEW `active_users`' => $create,
                default => $empty,
            },
        );

        $executor = new \ZtdQuery\QueryExecutor($connection, new MySqlPlatform(), ZtdConfig::default());

        self::assertSame(
            "WITH `active_users` AS (SELECT 1 AS id)\nSELECT * FROM active_users",
            $executor->rewrite('SELECT * FROM active_users')->sql(),
        );
    }

    public function testCreateRewriterProvidesIndependentSqlBehavior(): void
    {
        $statement = self::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([]);

        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn($statement);

        $config = new ZtdConfig();
        $platform = new MySqlPlatform();
        $executor = new \ZtdQuery\QueryExecutor($connection, $platform, $config);

        self::assertInstanceOf(MySqlResultColumnTypeResolver::class, $executor->platform()->resultColumnTypeResolver());
    }

    public function testReflectSchemaReadsTheServerSqlModeIntoTheRewriter(): void
    {
        $empty = self::createStub(StatementInterface::class);
        $empty->method('fetchAll')->willReturn([]);
        $session = self::createStub(StatementInterface::class);
        $session->method('fetchAll')->willReturn([[
            'ztd_version' => '8.0.36',
            'ztd_sql_mode' => 'STRICT_TRANS_TABLES,ANSI_QUOTES',
            'ztd_database' => 'app',
        ]]);
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturnCallback(
            static fn (string $sql): StatementInterface => str_contains($sql, '@@SESSION.sql_mode') ? $session : $empty,
        );
        $platform = new MySqlPlatform();
        $registry = $platform->reflectSchema($connection);
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        $sql = $platform->createRewriter(new ShadowStore(), $registry, new ViewDefinitionSet())
            ->rewrite('SELECT "id" FROM "users"')
            ->sql();

        self::assertStringStartsWith('WITH `users` AS', $sql);
    }

    public function testCurrentDatabaseChangedMakesTheSessionFollowTheServersCurrentDatabase(): void
    {
        $current = 'a';
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturnCallback(static function (string $sql) use (&$current): StatementInterface {
            $rows = match (true) {
                str_starts_with($sql, 'SELECT VERSION()') => [['ztd_version' => '8.0.44', 'ztd_sql_mode' => '', 'ztd_database' => $current]],
                $sql === 'SELECT DATABASE() AS ztd_database' => [['ztd_database' => $current]],
                default => [],
            };
            $statement = self::createStub(StatementInterface::class);
            $statement->method('fetchAll')->willReturn($rows);

            return $statement;
        });
        $platform = new MySqlPlatform();
        $platform->currentDatabaseChanged();
        $registry = $platform->reflectSchema($connection);
        $store = new ShadowStore();
        $store->set('contacts', [['id' => 1, 'name' => 'tenant-a']]);
        $rewriter = $platform->createRewriter($store, $registry, new ViewDefinitionSet());

        $current = 'b';
        $platform->currentDatabaseChanged();
        $rewriter->rewrite('SELECT 1');

        self::assertSame([], $store->get('contacts'));
    }

    public function testCopySupportDescribesTheDialect(): void
    {
        self::assertNull((new MySqlPlatform())->copySupport());
    }

    public function testParameterBindingCompilerDescribesTheDialect(): void
    {
        self::assertNull((new MySqlPlatform())->parameterBindingCompiler());
    }

    public function testResultColumnTypeResolverDescribesTheDialect(): void
    {
        self::assertInstanceOf(MySqlResultColumnTypeResolver::class, (new MySqlPlatform())->resultColumnTypeResolver());
    }

    #[CoversNothing]
    public function testFuzzTargetNamesARefusalOfWhatZtdNeverSimulatesApart(): void
    {
        $refusal = DatabaseException::refusing(UnsupportedSqlException::notSimulated('GRANT `name` TO CURRENT_USER'));

        self::assertSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], (new BehaviorTarget('mysql:host=127.0.0.1'))->rejection($refusal));
    }

    #[CoversNothing]
    public function testFuzzTargetNamesTheRefusalOfLoadDataWithoutLocalApart(): void
    {
        $refusal = DatabaseException::refusing(UnsupportedSqlException::notSimulated("LOAD DATA INFILE '/tmp/a' INTO TABLE items", LoadDataStatement::SERVER_FILE));

        self::assertSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], (new BehaviorTarget('mysql:host=127.0.0.1'))->rejection($refusal));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerRefusalsOfWhatZtdSimulates(): iterable
    {
        yield 'several statements' => ['Multi-statement'];
        yield 'no statement' => ['Empty or unparseable'];
        yield 'a statement it cannot analyze' => ['Cannot analyze'];
        yield 'a write it cannot project' => ['Statement type not supported by transformer'];
        yield 'unsupported syntax of a simulated kind' => ['Unsupported ALTER TABLE operation'];
    }

    #[CoversNothing]
    #[DataProvider('providerRefusalsOfWhatZtdSimulates')]
    public function testFuzzTargetComparesEveryOtherRefusal(string $category): void
    {
        $refusal = DatabaseException::refusing(new UnsupportedSqlException('SELECT 1', $category));

        self::assertNotSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], (new BehaviorTarget('mysql:host=127.0.0.1'))->rejection($refusal));
    }
}
