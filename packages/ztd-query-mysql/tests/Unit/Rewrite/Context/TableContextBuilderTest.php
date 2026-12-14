<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Context;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Partition\TablePartitioning;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinition;
use ZtdQuery\Schema\ViewDefinitionSet;

#[CoversClass(TableContextBuilder::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(MySqlColumnTypeMapper::class)]
final class TableContextBuilderTest extends TestCase
{
    public function testBuildTableContextCollectsShadowRowsSchemasAndViews(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(20) NOT NULL UNIQUE, n INT DEFAULT 3, g INT AS (id + 1))');
        $empty = (new MySqlSchemaParser())->parse('CREATE TABLE empty_t (a INT)');
        self::assertNotNull($users);
        self::assertNotNull($empty);
        $registry->register('users', $users);
        $registry->register('empty_t', $empty);
        $views = new ViewDefinitionSet();
        $views->register('v', new ViewDefinition('SELECT id FROM users', ['users']));
        $views->register('users', new ViewDefinition('SELECT 1', []));

        $context = (new TableContextBuilder(
            $registry,
            ['users' => [['id' => 1, 'email' => 'a']], 'logs' => [['a' => 1], ['b' => 2, 'a' => 3]]],
            $views,
        ))->buildTableContext();

        self::assertEquals([
            'users' => [
                'rows' => [['id' => 1, 'email' => 'a']],
                'columns' => ['id', 'email', 'n', 'g'],
                'columnTypes' => [
                    'id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
                    'email' => new ColumnDeclaration(ColumnTypeFamily::STRING, 'VARCHAR(20)'),
                    'n' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
                    'g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
                ],
                'columnDefaults' => ['n' => '3'],
                'identityStrategies' => ['id' => IdentityGenerationStrategy::MaxValue],
                'generatedExpressions' => ['g' => 'id + 1'],
                'notNullColumns' => ['id', 'email'],
                'primaryKeys' => ['id'],
                'candidateKeys' => ['PRIMARY' => ['id'], 'email' => ['email']],
                'partitioning' => null,
            ],
            'logs' => [
                'rows' => [['a' => 1], ['b' => 2, 'a' => 3]],
                'columns' => ['a', 'b'],
                'columnTypes' => [],
                'columnDefaults' => [],
                'identityStrategies' => [],
                'generatedExpressions' => [],
                'primaryKeys' => [],
                'candidateKeys' => [],
            ],
            'empty_t' => [
                'rows' => [],
                'columns' => ['a'],
                'columnTypes' => ['a' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT')],
                'columnDefaults' => [],
                'identityStrategies' => [],
                'generatedExpressions' => [],
                'notNullColumns' => [],
                'primaryKeys' => [],
                'candidateKeys' => [],
                'partitioning' => null,
            ],
            'v' => ['viewSql' => 'SELECT id FROM users'],
        ], $context);
    }

    public function testBuildTableContextIsEmptyForAnEmptySession(): void
    {
        self::assertSame([], (new TableContextBuilder(new TableDefinitionRegistry(), [], new ViewDefinitionSet()))->buildTableContext());
    }

    public function testContextFromDefinitionCarriesTheDefinitionAndRows(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (a INT PRIMARY KEY, b INT) PARTITION BY RANGE (a) (PARTITION p0 VALUES LESS THAN MAXVALUE)');
        self::assertNotNull($definition);

        self::assertEquals([
            'rows' => [['a' => 1, 'b' => 2]],
            'columns' => ['a', 'b'],
            'columnTypes' => [
                'a' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
                'b' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
            ],
            'columnDefaults' => [],
            'identityStrategies' => [],
            'generatedExpressions' => [],
            'notNullColumns' => ['a'],
            'primaryKeys' => ['a'],
            'candidateKeys' => ['PRIMARY' => ['a']],
            'partitioning' => new TablePartitioning(['p0' => 'TRUE']),
        ], TableContextBuilder::contextFromDefinition($definition, [['a' => 1, 'b' => 2]]));
    }

    public function testColumnsFromRowsKeepsFirstSeenOrder(): void
    {
        self::assertSame(['x', 'y', 'z'], TableContextBuilder::columnsFromRows([['x' => 1, 'y' => 2], ['z' => 3, 'x' => 4], []]));
    }

    public function testColumnsFromRowsIsEmptyWithoutRows(): void
    {
        self::assertSame([], TableContextBuilder::columnsFromRows([]));
    }
}
