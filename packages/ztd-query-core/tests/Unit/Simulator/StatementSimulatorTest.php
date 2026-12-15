<?php

declare(strict_types=1);

namespace Tests\Unit\Simulator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fake\ExceptionThrowingRewriter;
use Tests\Fake\FixedRewriter;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\QueryExecutor;
use ZtdQuery\ResultSelectRunner;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\RewriteRefusal;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\ReferentialIntegrityEnforcer;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTransactions;
use ZtdQuery\Simulator\StatementSimulator;

#[UsesClass(ZtdConfig::class)]
#[UsesClass(\ZtdQuery\Session::class)]
#[UsesClass(\ZtdQuery\Schema\ViewDefinitionSet::class)]
#[UsesClass(DatabaseException::class)]
#[UsesClass(UnsupportedSqlException::class)]
#[UsesClass(RewritePlan::class)]
#[UsesClass(ResultSelectRunner::class)]
#[UsesClass(ResultSet::class)]
#[UsesClass(InsertMutation::class)]
#[UsesClass(MutationImpact::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(ShadowTransactions::class)]
#[UsesClass(ReferentialIntegrityEnforcer::class)]
#[UsesClass(QueryExecutor::class)]
#[CoversClass(StatementSimulator::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyCascade::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyEnds::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyIntegrity::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\ConflictSearch::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(\ZtdQuery\Shadow\ParentKeyLookup::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMultiset::class)]
#[UsesClass(\ZtdQuery\Shadow\ShadowApplication::class)]
#[UsesClass(\ZtdQuery\Shadow\TableTransitions::class)]
#[UsesClass(RewriteRefusal::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(\ZtdQuery\Shadow\Write\ProposalColumns::class)]
#[UsesClass(\ZtdQuery\Shadow\Write\ProposedRow::class)]
#[UsesClass(\ZtdQuery\Shadow\Write\WritePolicy::class)]
final class StatementSimulatorTest extends TestCase
{
    public function testUnsupportedSqlThrows(): void
    {
        $shadowStore = new ShadowStore();
        $connection = static::createStub(ConnectionInterface::class);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new ExceptionThrowingRewriter(new UnsupportedSqlException('DROP TABLE users', 'Unsupported')),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            $connection
        );
        $simulator = new StatementSimulator($executor);

        $this->expectException(DatabaseException::class);

        $simulator->simulate('DROP TABLE users', fn () => false);
    }

    public function testReadStatementReturnsRowCount(): void
    {
        $shadowStore = new ShadowStore();
        $connection = static::createStub(ConnectionInterface::class);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FixedRewriter(new RewritePlan('SELECT 1 AS id', QueryKind::READ)),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            $connection
        );
        $simulator = new StatementSimulator($executor);

        $statement = static::createStub(StatementInterface::class);
        $statement->method('rowCount')->willReturn(1);

        $result = $simulator->simulate('SELECT 1 AS id', function (string $sql) use ($statement) {
            return $statement;
        });

        self::assertSame(1, $result);
    }

    public function testReadStatementReturnsFalseWhenExecutorFails(): void
    {
        $shadowStore = new ShadowStore();
        $connection = static::createStub(ConnectionInterface::class);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FixedRewriter(new RewritePlan('SELECT 1 AS id', QueryKind::READ)),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            $connection
        );
        $simulator = new StatementSimulator($executor);

        $result = $simulator->simulate('SELECT 1 AS id', fn () => false);

        self::assertFalse($result);
    }

    public function testWriteStatementUpdatesShadowStore(): void
    {
        $store = new ShadowStore();
        $connection = static::createStub(ConnectionInterface::class);

        $resultStatement = static::createStub(StatementInterface::class);
        $resultStatement->method('fetchAll')->willReturn([
            ['id' => 2, 'name' => 'Bob'],
        ]);
        $connection->method('query')->willReturn($resultStatement);

        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FixedRewriter(new RewritePlan('SELECT 2 AS id, \'Bob\' AS name', QueryKind::WRITE_SIMULATED, new InsertMutation('users'))),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            $connection
        );
        $simulator = new StatementSimulator($executor);

        $executorStatement = static::createStub(StatementInterface::class);
        $executorStatement->method('fetchAll')->willReturn([
            ['id' => 2, 'name' => 'Bob'],
        ]);

        $result = $simulator->simulate('INSERT INTO users VALUES (2, \'Bob\')', function (string $sql) use ($executorStatement) {
            return $executorStatement;
        });

        self::assertSame(1, $result);
        $rows = $store->get('users');
        self::assertCount(1, $rows);
        self::assertSame('Bob', $rows[0]['name']);
        self::assertSame(2, $rows[0]['id']);
    }

    public function testSimulateRefusesAWriteThePlanCarriesNoMutationFor(): void
    {
        $shadowStore = new ShadowStore();
        $connection = static::createStub(ConnectionInterface::class);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FixedRewriter(new RewritePlan('SELECT 1 AS id', QueryKind::WRITE_SIMULATED)),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            $connection
        );
        $simulator = new StatementSimulator($executor);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing shadow mutation');

        $simulator->simulate('UPDATE users SET name = \'Bob\' WHERE id = 1', fn () => false);
    }
}
