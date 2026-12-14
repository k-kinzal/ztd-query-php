<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(AlterTableMutation::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
#[UsesClass(MySqlRewriter::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Table\AlteredTableRows::class)]
#[UsesClass(\ZtdQuery\Exception\DuplicateKeyException::class)]
#[UsesClass(\ZtdQuery\Exception\NotNullViolationException::class)]
#[UsesClass(\ZtdQuery\Exception\ForeignKeyViolationException::class)]
final class AlterTableMutationTest extends TestCase
{
    public function testApplyAddColumnAddsNewColumn(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN email VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $newDef = $registry->get('users');
        self::assertNotNull($newDef);
        self::assertContains('email', $newDef->columns);
    }

    public function testApplyAddColumnPreservesForeignKeyMetadata(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse(
            'CREATE TABLE children (id INT PRIMARY KEY, parent_id INT, CONSTRAINT fk_parent '
            . 'FOREIGN KEY (parent_id) REFERENCES parents (id) ON DELETE CASCADE ON UPDATE CASCADE)'
        );
        self::assertNotNull($definition);
        $registry->register('children', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE children ADD COLUMN label VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $foreignKey = $registry->get('children')?->foreignKeys['fk_parent'] ?? null;
        self::assertNotNull($foreignKey);
        self::assertSame(['parent_id'], $foreignKey->columns);
        self::assertSame(['id'], $foreignKey->referencedColumns);
        self::assertSame('CASCADE', $foreignKey->onDelete->value);
        self::assertSame('CASCADE', $foreignKey->onUpdate->value);
    }

    public function testApplyAddColumnPreservesPartitionMetadata(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE events (id INT, event_date DATE) '
            . 'PARTITION BY RANGE (YEAR(event_date)) ('
            . 'PARTITION p2024 VALUES LESS THAN (2025), PARTITION pmax VALUES LESS THAN MAXVALUE)');
        self::assertNotNull($definition);
        $registry->register('events', $definition);

        $mutation = (new MySqlRewriter(new ShadowStore(), $registry))->rewrite('ALTER TABLE events ADD COLUMN label VARCHAR(255)')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply(new ShadowStore(), []);

        $newDefinition = $registry->get('events');
        self::assertNotNull($newDefinition);
        self::assertContains('label', $newDefinition->columns);
        self::assertSame(
            ['(YEAR(event_date)) >= 2025'],
            $newDefinition->partitioning?->predicatesFor(['pmax']),
        );
    }

    public function testApplyAddColumnPreservesQuotedForeignKeyIdentifiers(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse(
            'CREATE TABLE children (`child id` INT PRIMARY KEY, `parent id` INT, CONSTRAINT `fk parent` '
            . 'FOREIGN KEY (`parent id`) REFERENCES `parent table` (`parent key`) '
            . 'ON DELETE CASCADE ON UPDATE CASCADE)'
        );
        self::assertNotNull($definition);
        $registry->register('children', $definition);

        $alterPlan = (new MySqlRewriter(new ShadowStore(), $registry))->rewrite('ALTER TABLE children ADD COLUMN label VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply(new ShadowStore(), []);

        $foreignKey = $registry->get('children')?->foreignKeys['fk parent'] ?? null;
        self::assertNotNull($foreignKey);
        self::assertSame(['parent id'], $foreignKey->columns);
        self::assertSame('parent table', $foreignKey->referencedTable);
        self::assertSame(['parent key'], $foreignKey->referencedColumns);
    }

    public function testApplyAddColumnWithoutColumnKeyword(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD name VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $newDef = $registry->get('users');
        self::assertNotNull($newDef);
        self::assertContains('name', $newDef->columns);
    }

    public function testApplyAddColumnThrowsExceptionWhenColumnExists(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN name VARCHAR(100)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }


    public function testApplyDropColumnThrowsExceptionWhenColumnNotFound(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users DROP COLUMN email');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyModifyColumnModifiesColumnDefinition(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users MODIFY COLUMN name VARCHAR(255) NOT NULL');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $newDef = $registry->get('users');
        self::assertNotNull($newDef);
        self::assertContains('name', $newDef->columns);
    }

    public function testApplyModifyColumnThrowsExceptionWhenColumnNotFound(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users MODIFY COLUMN email VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }


    public function testApplyChangeColumnThrowsExceptionWhenColumnNotFound(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users CHANGE COLUMN email new_email VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyThrowsExceptionWhenTableNotFound(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $this->expectException(UnknownSchemaException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN email VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testTableNameReturnsTableName(): void
    {
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $alterPlan = (new MySqlRewriter(new ShadowStore(), $registry))->rewrite('ALTER TABLE users ADD COLUMN email VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }


    public function testApplyRenameColumnThrowsExceptionWhenColumnNotFound(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users RENAME COLUMN email TO new_email');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyDropPrimaryKeyRemovesPrimaryKey(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users DROP PRIMARY KEY');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $newDef = $registry->get('users');
        self::assertNotNull($newDef);
        self::assertSame([], $newDef->primaryKeys);
    }

    public function testBuildCreateTableSqlPreservesNotNull(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100) NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN email TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertContains('name', $def->notNullColumns);
        self::assertContains('email', $def->columns);
    }

    public function testBuildCreateTableSqlSinglePrimaryKey(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN email TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertSame(['id'], $def->primaryKeys);
    }

    public function testBuildCreateTableSqlCompositePrimaryKey(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE order_items (order_id INT NOT NULL, item_id INT NOT NULL, qty INT, PRIMARY KEY (order_id, item_id))');
        self::assertNotNull($definition);
        $registry->register('order_items', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE order_items ADD COLUMN note TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('order_items');
        self::assertNotNull($def);
        self::assertContains('order_id', $def->primaryKeys);
        self::assertContains('item_id', $def->primaryKeys);
        self::assertCount(2, $def->primaryKeys);
    }

    public function testBuildCreateTableSqlPreservesUniqueConstraints(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(255), UNIQUE KEY uk_email (email))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN phone VARCHAR(20)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertNotEmpty($def->uniqueConstraints);
    }



    public function testAddPrimaryKey(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE data (id INT NOT NULL, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('data', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE data ADD PRIMARY KEY (`id`)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('data');
        self::assertNotNull($def);
        self::assertContains('id', $def->columns);
    }

    public function testAddForeignKeySkipped(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders ADD FOREIGN KEY (user_id) REFERENCES users(id)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertNotNull($registry->get('orders'));
    }

    public function testDropForeignKeySkipped(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders DROP FOREIGN KEY fk_user');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertNotNull($registry->get('orders'));
    }

    public function testLockOnlyAlterLeavesTheTableAsItIs(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users LOCK = EXCLUSIVE');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertSame(['id', 'name'], $registry->get('users')->columns ?? []);
    }

    public function testBuildCreateTableSqlUsesTypedColumnNativeType(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(
            ['id', 'price'],
            ['id' => 'INT', 'price' => 'DECIMAL(10,2)'],
            ['id'],
            ['id'],
            [],
            [
                'id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
                'price' => new ColumnDeclaration(ColumnTypeFamily::DECIMAL, 'DECIMAL(10,2)'),
            ],
        ));
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN note TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('note', $def->columns);
        self::assertContains('id', $def->columns);
        self::assertContains('price', $def->columns);
    }

    public function testMultipleAlterOperations(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100), email TEXT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users DROP COLUMN email, ADD COLUMN phone VARCHAR(20)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertNotContains('email', $def->columns);
        self::assertContains('phone', $def->columns);
    }

    public function testDropColumnWithEmptyStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users DROP COLUMN name');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertNotContains('name', $def->columns);
    }

    public function testAlterDropDefaultIsSimulated(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100) DEFAULT "test")');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ALTER COLUMN name DROP DEFAULT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertContains('name', $registry->get('users')->columns ?? []);
    }

    public function testModifyWithoutColumnKeyword(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users MODIFY name VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertContains('name', $def->columns);
    }




    public function testBuildCreateTableSqlCorrectTypedColumnNativeType(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(
            ['id', 'val'],
            ['id' => 'INT', 'val' => 'TEXT'],
            ['id'],
            ['id'],
            [],
            [
                'id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
                'val' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT'),
            ],
        ));
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN extra INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('extra', $def->columns);
        self::assertContains('id', $def->columns);
        self::assertContains('val', $def->columns);
    }

    public function testBuildCreateTableSqlFallsBackToColumnTypesWhenNoTypedColumn(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(
            ['id', 'val'],
            ['id' => 'INT', 'val' => 'TEXT'],
            ['id'],
            ['id'],
            [],
            ['id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT')],
        ));
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN extra INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('val', $def->columns);
    }

    public function testBuildCreateTableSqlFallsBackToTextWhenNoTypes(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(
            ['id', 'val'],
            [],
            [],
            [],
            [],
            [],
        ));
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN extra INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('extra', $def->columns);
    }

    public function testApplyUnregistersOldTableBeforeRegistering(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN email TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertContains('email', $def->columns);
        self::assertContains('id', $def->columns);
        self::assertContains('name', $def->columns);
    }

    public function testBuildCreateTableSqlCompositePrimaryKeyProducesBacktickedColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (a INT NOT NULL, b INT NOT NULL, c TEXT, PRIMARY KEY (a, b))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN d TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertCount(2, $def->primaryKeys);
        self::assertContains('a', $def->primaryKeys);
        self::assertContains('b', $def->primaryKeys);
    }

    public function testBuildCreateTableSqlUniqueConstraintsProducesBacktickedColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, email VARCHAR(255), UNIQUE KEY uk_email (email))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN phone VARCHAR(20)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertNotEmpty($def->uniqueConstraints);
        $matches = array_values(array_filter($def->uniqueConstraints, static fn (array $cols): bool => in_array('email', $cols, true)));
        self::assertNotEmpty($matches);
        self::assertSame(['email'], $matches[0]);
    }


    public function testAlterSetDefaultIsSimulated(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite("ALTER TABLE t ALTER COLUMN name SET DEFAULT 'test'");
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertSame("'test'", $registry->get('t')->columnDefaults['name'] ?? null);
    }


    public function testModifyColumnChangesType(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t MODIFY COLUMN name TEXT NOT NULL');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('name', $def->notNullColumns);
    }

    public function testAddPrimaryKeyPopulatesPrimaryKeys(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE data (id INT NOT NULL, name VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('data', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE data ADD PRIMARY KEY (`id`)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('data');
        self::assertNotNull($def);
        self::assertContains('id', $def->primaryKeys);
        self::assertCount(1, $def->primaryKeys);
    }

    public function testAddCompositePrimaryKey(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE data (a INT NOT NULL, b INT NOT NULL, c TEXT)');
        self::assertNotNull($definition);
        $registry->register('data', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE data ADD PRIMARY KEY (`a`, `b`)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('data');
        self::assertNotNull($def);
        self::assertContains('a', $def->primaryKeys);
        self::assertContains('b', $def->primaryKeys);
        self::assertCount(2, $def->primaryKeys);
    }

    public function testDropPrimaryKeyRemovesCompositePrimaryKey(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (a INT NOT NULL, b INT NOT NULL, c TEXT, PRIMARY KEY (a, b))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP PRIMARY KEY');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame([], $def->primaryKeys);
    }

    public function testDropColumnUpdatesFieldsArrayValues(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (a INT PRIMARY KEY, b TEXT, c TEXT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP COLUMN b');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['a', 'c'], $def->columns);
    }

    public function testRenameTableUnregistersOldName(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE old_t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('old_t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE old_t RENAME TO new_t');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertNull($registry->get('old_t'));
        self::assertNotNull($registry->get('new_t'));
        self::assertSame(['id'], $registry->get('new_t')->columns);
    }

    public function testModifyColumnUpdatesColumnTypeInSchema(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, val VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t MODIFY COLUMN val TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('val', $def->columns);
        self::assertSame(['id', 'val'], $def->columns);
    }

    public function testAddColumnBacktickNameNormalized(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN `email` VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('email', $def->columns);
    }

    public function testApplyUnregistersOldDefinitionBeforeReregistering(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN email VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertContains('email', $def->columns);
        self::assertCount(3, $def->columns);
    }

    public function testBuildCreateTableSqlCompositePrimaryKeyWrapsBackticks(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE items (order_id INT NOT NULL, product_id INT NOT NULL, qty INT, PRIMARY KEY (order_id, product_id))');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE items ADD COLUMN note TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('items');
        self::assertNotNull($def);
        self::assertContains('note', $def->columns);
        self::assertSame(['order_id', 'product_id'], $def->primaryKeys);
    }

    public function testBuildCreateTableSqlUniqueConstraintWrapsBackticks(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, email VARCHAR(255), UNIQUE KEY uk_email (email))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN name VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('name', $def->columns);
        self::assertNotEmpty($def->uniqueConstraints);
        self::assertArrayHasKey('uk_email', $def->uniqueConstraints);
        self::assertSame(['email'], $def->uniqueConstraints['uk_email']);
    }

    public function testApplyAddForeignKeyDoesNotThrow(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders ADD FOREIGN KEY (user_id) REFERENCES users(id)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('orders');
        self::assertNotNull($def);
        self::assertSame(['id', 'user_id'], $def->columns);
    }

    public function testApplyDropForeignKeyDoesNotThrow(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders DROP FOREIGN KEY fk_user');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('orders');
        self::assertNotNull($def);
        self::assertSame(['id', 'user_id'], $def->columns);
    }


    public function testApplyAlterSetDefaultIsHandledViaRewriter(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite("ALTER TABLE t ALTER COLUMN name SET DEFAULT 'test'");
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $mutation->apply($store, []);
        self::assertSame("'test'", $registry->get('t')?->columnDefaults['name'] ?? null);
    }

    public function testModifyColumnWithMultipleFieldsOnlyModifiesTarget(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, a VARCHAR(100), b VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t MODIFY COLUMN a TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('a', $def->columns);
        self::assertContains('b', $def->columns);
        self::assertSame('TEXT', $def->columnTypes['a']);
    }


    public function testDropPrimaryKeyRemovesPkFromDefinition(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP PRIMARY KEY');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame([], $def->primaryKeys);
    }

    public function testAddPrimaryKeyDoesNotRemoveExistingColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (a INT, b INT, c VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD PRIMARY KEY (a, b)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('a', $def->columns);
        self::assertContains('b', $def->columns);
        self::assertContains('c', $def->columns);
    }


    public function testDropColumnNotFoundThrows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP COLUMN nonexistent');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testModifyColumnNotFoundThrows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t MODIFY COLUMN nonexistent TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testChangeColumnNotFoundThrows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t CHANGE COLUMN nonexistent new_col TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testRenameColumnNotFoundThrows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME COLUMN nonexistent TO new_col');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }


    public function testBuildCreateTableSqlColumnWithNoTypedColumnFallsBackToColumnTypes(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            [],
            [],
        );
        $registry->register('t', $definition);
        $schemaParser = new MySqlSchemaParser();
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN email TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('email', $def->columns);
        self::assertContains('id', $def->columns);
        self::assertContains('name', $def->columns);
    }

    public function testApplyUnregistersOldDefinitionAndRegistersNew(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $originalDef = $registry->get('t');
        self::assertNotNull($originalDef);
        self::assertCount(2, $originalDef->columns);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN email VARCHAR(100)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $newDef = $registry->get('t');
        self::assertNotNull($newDef);
        self::assertCount(3, $newDef->columns);
        self::assertSame(['id', 'name', 'email'], $newDef->columns);
    }

    public function testBuildCreateTableSqlCompositePkBacktickWrappingExact(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE items (a INT NOT NULL, b INT NOT NULL, c TEXT, PRIMARY KEY (a, b))');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE items ADD COLUMN d INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('items');
        self::assertNotNull($def);
        self::assertSame(['a', 'b'], $def->primaryKeys);
        self::assertContains('d', $def->columns);
    }

    public function testBuildCreateTableSqlUniqueConstraintClosingParenthesisExact(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, email VARCHAR(255), slug VARCHAR(255), UNIQUE KEY uk_email (email), UNIQUE KEY uk_slug (slug))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN name TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertArrayHasKey('uk_email', $def->uniqueConstraints);
        self::assertSame(['email'], $def->uniqueConstraints['uk_email']);
        self::assertArrayHasKey('uk_slug', $def->uniqueConstraints);
        self::assertSame(['slug'], $def->uniqueConstraints['uk_slug']);
    }

    public function testApplyAddForeignKeyLeavesSchemaUnchanged(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders ADD FOREIGN KEY (user_id) REFERENCES users(id)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('orders');
        self::assertNotNull($def);
        self::assertSame(['id', 'user_id'], $def->columns);
        self::assertSame(['id'], $def->primaryKeys);
    }

    public function testApplyDropForeignKeyLeavesSchemaUnchanged(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders DROP FOREIGN KEY fk_user');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('orders');
        self::assertNotNull($def);
        self::assertSame(['id', 'user_id'], $def->columns);
        self::assertSame(['id'], $def->primaryKeys);
    }




    public function testApplyDropColumnWithoutColumnKeywordRemovesColumn(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255), extra TEXT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP extra');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['id', 'name'], $def->columns);
        self::assertNotContains('extra', $def->columns);
    }


    public function testApplyAddPrimaryKeyPreservesAllColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT, name VARCHAR(255), email TEXT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD PRIMARY KEY (id)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['id', 'name', 'email'], $def->columns);
    }

    public function testApplyDropPrimaryKeyRemovesPkConstraint(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP PRIMARY KEY');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame([], $def->primaryKeys);
        self::assertContains('id', $def->columns);
        self::assertContains('name', $def->columns);
    }

    public function testApplyModifyColumnPreservesOtherColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, a VARCHAR(50), b VARCHAR(50), c VARCHAR(50))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t MODIFY b TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['id', 'a', 'b', 'c'], $def->columns);
        self::assertSame('TEXT', $def->columnTypes['b']);
        self::assertSame('VARCHAR(50)', $def->columnTypes['a'] ?? '');
    }

    public function testApplyNotNullColumnPreservesNotNullInRoundTrip(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT NOT NULL PRIMARY KEY, name VARCHAR(255) NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN email VARCHAR(100)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('id', $def->notNullColumns);
        self::assertContains('name', $def->notNullColumns);
    }

    public function testApplySchemaNotFoundThrows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $this->expectException(UnknownSchemaException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE nonexistent ADD COLUMN x INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyChangeColumnNotFoundThrows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t CHANGE nonexistent new_col TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyRenameColumnNotFoundThrowsException(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(InvalidStatementException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME COLUMN nonexistent TO new_col');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testBuildCreateTableSqlFallsBackToTextWhenNoColumnTypes(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(
            ['id', 'val'],
            [],
            [],
            [],
            [],
            [],
        );
        $registry->register('t', $definition);
        $schemaParser = new MySqlSchemaParser();
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN extra INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('extra', $def->columns);
        self::assertContains('id', $def->columns);
        self::assertContains('val', $def->columns);
    }

    public function testApplyDropColumnEmptyStoreDoesNotModifyStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255), extra TEXT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP COLUMN extra');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertSame([], $store->get('t'));
        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertNotContains('extra', $def->columns);
    }

    public function testApplyRenameTableEmptyStoreTransfersEmpty(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE src (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('src', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE src RENAME TO dst');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertSame([], $store->get('src'));
        self::assertSame([], $store->get('dst'));
        self::assertTrue($registry->has('dst'));
    }


    public function testApplyRenameColumnEmptyStoreDoesNotModifyStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, old_col VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME COLUMN old_col TO new_col');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertSame([], $store->get('t'));
        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('new_col', $def->columns);
    }

    public function testApplyUnsupportedAlterThrowsException(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(UnsupportedSqlException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD INDEX idx_id (id)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyAlterDropDefaultIsHandled(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ALTER COLUMN name DROP DEFAULT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $mutation->apply($store, []);
        self::assertSame(null, $registry->get('t')?->columnDefaults['name'] ?? null);
    }

    public function testApplyAddKeyThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(UnsupportedSqlException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD KEY idx_name (name)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyRenameIndexThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(UnsupportedSqlException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME INDEX old_idx TO new_idx');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyRenameKeyThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(UnsupportedSqlException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME KEY old_key TO new_key');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testBuildCreateTableSqlCompositePkContainsBacktickWrappedColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (a INT NOT NULL, b INT NOT NULL, PRIMARY KEY (a, b))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN c TEXT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['a', 'b'], $def->primaryKeys);
        self::assertContains('c', $def->columns);
    }

    public function testBuildCreateTableSqlUniqueConstraintContainsClosingParenthesis(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, email VARCHAR(255), UNIQUE KEY uk_email (email))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN phone VARCHAR(20)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertArrayHasKey('uk_email', $def->uniqueConstraints);
        self::assertSame(['email'], $def->uniqueConstraints['uk_email']);
    }

    public function testBuildCreateTableSqlColumnTypeFallbackToColumnTypes(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(
            ['id', 'val'],
            ['id' => 'INT', 'val' => 'VARCHAR(100)'],
            ['id'],
            [],
            [],
            [],
        ));
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN extra INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('extra', $def->columns);
        self::assertSame(['id'], $def->primaryKeys);
    }

    public function testRenameColumnEmptyStoreDoesNotModifyStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, old_col VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME COLUMN old_col TO new_col');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('new_col', $def->columns);
        self::assertNotContains('old_col', $def->columns);
        self::assertSame([], $store->get('t'));
    }


    public function testRenameTableEmptyStoreDoesNotModifyStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME TO t2');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
        self::assertNotNull($registry->get('t2'));
        self::assertNull($registry->get('t'));
        self::assertSame([], $store->get('t'));
        self::assertSame([], $store->get('t2'));
    }


    public function testAddColumnWithBacktickedNameIsNormalized(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN `new_col` VARCHAR(100)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('new_col', $def->columns);
        self::assertNotContains('`new_col`', $def->columns);
    }

    public function testDropColumnWithoutColumnKeywordRemovesColumn(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, a TEXT, b TEXT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP a');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertNotContains('a', $def->columns);
        self::assertContains('b', $def->columns);
    }


    public function testApplyAddIndexThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(UnsupportedSqlException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD INDEX idx_name (name)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyDropIndexThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(UnsupportedSqlException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP INDEX idx_name');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyDropKeyThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();
        $this->expectException(UnsupportedSqlException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP KEY idx_name');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }


    public function testDropColumnUpdatesFieldsArrayIndices(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (a INT PRIMARY KEY, b TEXT, c TEXT, d TEXT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t DROP COLUMN b');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['a', 'c', 'd'], $def->columns);
        self::assertNotContains('b', $def->columns);
    }

    public function testModifyColumnPreservesOtherColumnTypes(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, a INT, b VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t MODIFY COLUMN a BIGINT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['id', 'a', 'b'], $def->columns);
        self::assertContains('b', $def->columns);
    }

    public function testApplySchemaNotFoundThrowsException(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $this->expectException(UnknownSchemaException::class);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE nonexistent ADD COLUMN x INT');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);
    }

    public function testApplyRenameTableRegistersNewNameInRegistry(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE alpha (id INT PRIMARY KEY, name TEXT)');
        self::assertNotNull($definition);
        $registry->register('alpha', $definition);
        $store = new ShadowStore();
        $store->set('alpha', [['id' => 1, 'name' => 'test']]);

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE alpha RENAME TO beta');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $betaDef = $registry->get('beta');
        self::assertNotNull($betaDef);
        self::assertContains('id', $betaDef->columns);
        self::assertContains('name', $betaDef->columns);
        self::assertSame('alpha', $mutation->tableName());
        self::assertNull($registry->get('alpha'));
    }

    public function testApplyAddForeignKeyDoesNotAffectColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders ADD FOREIGN KEY (user_id) REFERENCES users(id)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('orders');
        self::assertNotNull($def);
        self::assertSame(['id', 'user_id'], $def->columns);
    }

    public function testApplyDropForeignKeyDoesNotAffectColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($definition);
        $registry->register('orders', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE orders DROP FOREIGN KEY fk_user');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('orders');
        self::assertNotNull($def);
        self::assertSame(['id', 'user_id'], $def->columns);
    }

    public function testBuildCreateTableSqlWithCompositePrimaryKeyBackticks(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (a INT NOT NULL, b INT NOT NULL, c TEXT, PRIMARY KEY (a, b))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN d VARCHAR(255)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertSame(['a', 'b'], $def->primaryKeys);
        self::assertContains('d', $def->columns);
    }

    public function testBuildCreateTableSqlPreservesUniqueConstraintsAfterAddColumn(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, email VARCHAR(255), UNIQUE KEY uk_email (email))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t ADD COLUMN phone VARCHAR(20)');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertArrayHasKey('uk_email', $def->uniqueConstraints);
        self::assertSame(['email'], $def->uniqueConstraints['uk_email']);
        self::assertContains('phone', $def->columns);
    }

    public function testApplyRenameColumnUpdatesFieldNameInSchema(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, old_name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $store = new ShadowStore();

        $alterPlan = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE t RENAME COLUMN old_name TO new_name');
        $mutation = $alterPlan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($store, []);

        $def = $registry->get('t');
        self::assertNotNull($def);
        self::assertContains('new_name', $def->columns);
        self::assertNotContains('old_name', $def->columns);
    }

    public function testResultSelectReadsTheRowsTheChangedTableHolds(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), email VARCHAR(50))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        $mutation = (new MySqlRewriter(new ShadowStore(), $registry))->rewrite(
            "ALTER TABLE users DROP COLUMN email, CHANGE name full_name VARCHAR(40) NOT NULL, ADD COLUMN status ENUM('active', 'closed') NOT NULL",
        )->mutation();

        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertSame(
            "SELECT `id` AS `id`, CAST(`name` AS CHAR) AS `full_name`, CAST((X'616374697665') AS CHAR) AS `status` FROM `users` ORDER BY `users`.`id`",
            $mutation->resultSelect(),
        );
    }

    public function testResultSelectReturnsTheSelectItWasGiven(): void
    {
        $mutation = new AlterTableMutation(
            'ALTER TABLE users RENAME TO members',
            'users',
            'members',
            new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []),
            new TableDefinitionRegistry(),
            'SELECT `id` AS `id` FROM `users`',
        );

        self::assertSame('SELECT `id` AS `id` FROM `users`', $mutation->resultSelect());
    }

    public function testApplyRefusesAddPrimaryKeyOverDuplicatesAndLeavesTheTableAsItWas(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE c (id INT NOT NULL, name VARCHAR(10))');
        self::assertNotNull($definition);
        $registry->register('c', $definition);
        $store = new ShadowStore();
        $rows = [['id' => 1, 'name' => 'a'], ['id' => 1, 'name' => 'b']];
        $store->set('c', $rows);
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE c ADD PRIMARY KEY (id)')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        try {
            $mutation->apply($store, $rows);
            self::fail('ADD PRIMARY KEY over duplicates was accepted');
        } catch (\ZtdQuery\Exception\DuplicateKeyException $refusal) {
            self::assertSame("Duplicate entry '1' for key 'PRIMARY' in table 'c'.", $refusal->getMessage());
        }

        self::assertSame($definition, $registry->get('c'));
        self::assertFalse($registry->isRemoved('c'));
        self::assertSame($rows, $store->get('c'));
    }

    public function testApplyRefusesModifyToNotNullOverANull(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE c (id INT PRIMARY KEY, email VARCHAR(100))');
        self::assertNotNull($definition);
        $registry->register('c', $definition);
        $store = new ShadowStore();
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE c MODIFY COLUMN email VARCHAR(100) NOT NULL')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $this->expectException(\ZtdQuery\Exception\NotNullViolationException::class);

        $mutation->apply($store, [['id' => 1, 'email' => null]]);
    }

    public function testApplyRefusesAddForeignKeyOverAnOrphan(): void
    {
        $registry = new TableDefinitionRegistry();
        $parser = new MySqlSchemaParser();
        $parent = $parser->parse('CREATE TABLE p (id INT PRIMARY KEY)');
        $child = $parser->parse('CREATE TABLE ch (id INT PRIMARY KEY, parent_id INT)');
        self::assertNotNull($parent);
        self::assertNotNull($child);
        $registry->register('p', $parent);
        $registry->register('ch', $child);
        $store = new ShadowStore();
        $store->set('p', [['id' => 1]]);
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE ch ADD FOREIGN KEY (parent_id) REFERENCES p(id)')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $this->expectException(\ZtdQuery\Exception\ForeignKeyViolationException::class);

        $mutation->apply($store, [['id' => 1, 'parent_id' => 99]]);
    }

    public function testApplyAcceptsAddForeignKeyOverRowsThatReferenceExistingParents(): void
    {
        $registry = new TableDefinitionRegistry();
        $parser = new MySqlSchemaParser();
        $parent = $parser->parse('CREATE TABLE p (id INT PRIMARY KEY)');
        $child = $parser->parse('CREATE TABLE ch (id INT PRIMARY KEY, parent_id INT)');
        self::assertNotNull($parent);
        self::assertNotNull($child);
        $registry->register('p', $parent);
        $registry->register('ch', $child);
        $store = new ShadowStore();
        $store->set('p', [['id' => 1]]);
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE ch ADD FOREIGN KEY (parent_id) REFERENCES p(id)')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $mutation->apply($store, [['id' => 1, 'parent_id' => 1], ['id' => 2, 'parent_id' => null]]);

        self::assertSame(['ch_ibfk_1'], array_keys($registry->get('ch')->foreignKeys ?? []));
        self::assertSame([['id' => 1, 'parent_id' => 1], ['id' => 2, 'parent_id' => null]], $store->get('ch'));
    }

    #[TestWith(['ALTER TABLE scratch ADD COLUMN email VARCHAR(255)', 'scratch', true])]
    #[TestWith(['ALTER TABLE scratch RENAME TO renamed', 'renamed', true])]
    #[TestWith(['ALTER TABLE users ADD COLUMN email VARCHAR(255)', 'users', false])]
    #[TestWith(['ALTER TABLE users RENAME TO renamed', 'renamed', false])]
    public function testApplyKeepsWhetherTheTableIsTemporary(string $sql, string $table, bool $temporary): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('scratch', $definition, true);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $mutation = (new MySqlRewriter($store, $registry))->rewrite($sql)->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $mutation->apply($store, []);

        self::assertSame([true, $temporary], [$registry->has($table), $registry->isTemporary($table)]);
    }

    public function testApplyToATemporaryTableKeepsTheTableItHides(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        $temporary = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($users);
        self::assertNotNull($temporary);
        $registry->register('users', $users);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'a']]);
        $registry->register('users', $temporary, true);
        $store->hide('users');
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users ADD COLUMN v INT')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $mutation->apply($store, [['id' => 3, 'v' => null]]);
        $whileHidden = [$registry->isTemporary('users'), $registry->get('users')?->columns, $store->get('users')];
        $registry->markRemoved('users');
        $store->reveal('users');

        self::assertSame([true, ['id', 'v'], [['id' => 3, 'v' => null]]], $whileHidden);
        self::assertSame([$users, [['id' => 1, 'name' => 'a']]], [$registry->get('users'), $store->get('users')]);
    }

    public function testApplyRenamingATemporaryTablePutsBackTheTableItHidAndHidesTheTableOfItsNewName(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        $temporary = (new MySqlSchemaParser())->parse('CREATE TABLE scratch (v INT)');
        self::assertNotNull($users);
        self::assertNotNull($temporary);
        $registry->register('users', $users);
        $registry->register('other', $users);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->set('other', [['id' => 2]]);
        $registry->register('users', $temporary, true);
        $store->hide('users');
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE users RENAME TO other')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $mutation->apply($store, [['v' => 9]]);
        $renamed = [$registry->isTemporary('other'), $store->get('other'), $registry->get('users'), $store->get('users')];
        $registry->markRemoved('other');
        $store->reveal('other');

        self::assertSame([true, [['v' => 9]], $users, [['id' => 1]]], $renamed);
        self::assertSame([$users, [['id' => 2]]], [$registry->get('other'), $store->get('other')]);
    }

    public function testApplyRenamingATableToTheNameOfATemporaryTableLeavesItHidden(): void
    {
        $registry = new TableDefinitionRegistry();
        $base = (new MySqlSchemaParser())->parse('CREATE TABLE base2 (id INT, v INT)');
        $temporary = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT)');
        self::assertNotNull($base);
        self::assertNotNull($temporary);
        $registry->register('base2', $base);
        $registry->register('t', $temporary, true);
        $store = new ShadowStore();
        $store->hide('t');
        $store->set('t', [['id' => 7]]);
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE base2 RENAME TO t')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $mutation->apply($store, [['id' => 1, 'v' => 2]]);
        $whileHidden = [$registry->has('base2'), $registry->get('t'), $store->get('t')];
        $registry->markRemoved('t');
        $store->reveal('t');

        self::assertSame([false, $temporary, [['id' => 7]]], $whileHidden);
        self::assertSame([['id', 'v'], false, [['id' => 1, 'v' => 2]]], [$registry->get('t')?->columns, $registry->isTemporary('t'), $store->get('t')]);
    }

    #[TestWith(['CREATE TABLE scratch (id INT)', 'CREATE TABLE users (id INT)', true])]
    #[TestWith(['CREATE TABLE users (id INT)', 'CREATE TABLE scratch (id INT)', false])]
    public function testApplyRefusesANewNameATableOfTheSameKindHas(string $hidden, string $other, bool $temporary): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition, true);
        $hiddenDefinition = (new MySqlSchemaParser())->parse($hidden);
        self::assertNotNull($hiddenDefinition);
        $registry->registerHidden('users', $hiddenDefinition);
        $registry->register('source', $definition, $temporary);
        $store = new ShadowStore();
        $mutation = (new MySqlRewriter($store, $registry))->rewrite('ALTER TABLE source RENAME TO users')->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);

        $this->expectException(\ZtdQuery\Exception\TableAlreadyExistsException::class);

        $mutation->apply($store, []);
    }
}
