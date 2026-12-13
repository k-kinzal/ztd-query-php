<?php

declare(strict_types=1);

namespace Tests\Unit\Platform;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeConnection;
use Tests\Fake\FakeSqlRewriter;
use Tests\Fake\FakeStatement;
use Tests\Fake\SwitchedForeignKeysPlatform;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Session;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversNothing]
final class ForeignKeySettingTest extends TestCase
{
    public function testEnforcesForeignKeysIsAskedOfTheExecutorsConnectionBeforeEachWrite(): void
    {
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('parents', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('children', new TableDefinition(['id', 'parent_id'], ['id' => 'INT', 'parent_id' => 'INT'], ['id'], ['id'], [], foreignKeys: [
            'fk_parent' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $connection = new FakeConnection();
        $platform = new SwitchedForeignKeysPlatform(new FakeSqlRewriter($store, $registry));
        $executor = new QueryExecutor($connection, $platform, ZtdConfig::default(), new Session($store, $registry));

        $executor->processExecutedStatement(
            new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, new InsertMutation('children')),
            new FakeStatement([['id' => 1, 'parent_id' => 99]]),
        );
        $platform->enforced = true;

        self::assertSame([['id' => 1, 'parent_id' => 99]], $store->get('children'));
        self::assertSame([$connection], $platform->askedOf);
        $this->expectException(DatabaseException::class);

        $executor->processExecutedStatement(
            new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, new InsertMutation('children')),
            new FakeStatement([['id' => 2, 'parent_id' => 98]]),
        );
    }
}
