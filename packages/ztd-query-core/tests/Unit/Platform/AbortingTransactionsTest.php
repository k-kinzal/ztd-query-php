<?php

declare(strict_types=1);

namespace Tests\Unit\Platform;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AbortingPlatform;
use Tests\Fake\Attempt;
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
final class AbortingTransactionsTest extends TestCase
{
    public function testARefusedCommitRollsBackTheTransactionOnlyWhereTransactionsAbort(): void
    {
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('parents', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('children', new TableDefinition(['id', 'parent_id'], ['id' => 'INT', 'parent_id' => 'INT'], ['id'], ['id'], [], foreignKeys: [
            'fk_parent' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id'], deferred: true),
        ]));
        $aborting = new Session($store, $registry);
        $abortingExecutor = new QueryExecutor(new FakeConnection(), new AbortingPlatform(new FakeSqlRewriter($store, $registry)), ZtdConfig::default(), $aborting);
        $keptStore = $store->snapshot();
        $kept = new Session($keptStore, $registry);
        $platform = new SwitchedForeignKeysPlatform(new FakeSqlRewriter($keptStore, $registry));
        $platform->enforced = true;
        $keptExecutor = new QueryExecutor(new FakeConnection(), $platform, ZtdConfig::default(), $kept);
        $orphan = new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, new InsertMutation('children'));

        $aborting->beginTransaction();
        $abortingExecutor->processExecutedStatement($orphan, new FakeStatement([['id' => 1, 'parent_id' => 99]]));
        $kept->beginTransaction();
        $keptExecutor->processExecutedStatement($orphan, new FakeStatement([['id' => 1, 'parent_id' => 99]]));

        self::assertInstanceOf(DatabaseException::class, Attempt::of(static fn () => $abortingExecutor->assertCommittable()));
        self::assertInstanceOf(DatabaseException::class, Attempt::of(static fn () => $keptExecutor->assertCommittable()));
        self::assertSame([false, []], [$aborting->inTransaction(), $store->get('children')]);
        self::assertSame([true, [['id' => 1, 'parent_id' => 99]]], [$kept->inTransaction(), $keptStore->get('children')]);
    }
}
