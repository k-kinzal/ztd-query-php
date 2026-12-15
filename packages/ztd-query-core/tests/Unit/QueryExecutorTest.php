<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fake\FakeConnection;
use Tests\Fake\FakeSqlRewriter;
use Tests\Fake\FakeStatement;
use Tests\Fake\InsertIdRewriter;
use ZtdQuery\Config\UnknownSchemaBehavior;
use ZtdQuery\Config\UnsupportedSqlBehavior;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\MissingPrimaryKeyException;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Platform\CopySupport;
use ZtdQuery\Platform\CopyTarget;
use ZtdQuery\Platform\MissingResultColumnTypeResolver;
use ZtdQuery\Platform\ParameterBindingCompiler;
use ZtdQuery\Platform\ResultColumnTypeResolver;
use ZtdQuery\QueryExecutor;
use ZtdQuery\ResultSelectRunner;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\RewriteRefusal;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\MutationRowIdentity;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\ReferentialIntegrityEnforcer;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\Row\RowPairing;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTransactions;
use ZtdQuery\Shadow\Write\ProposalColumns;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\ValueSource;
use ZtdQuery\Sql\TransactionStatement;

#[CoversClass(QueryExecutor::class)]
#[UsesClass(InvalidStatementException::class)]
#[UsesClass(RemovedTableException::class)]
#[UsesClass(DatabaseError::class)]
#[UsesClass(\ZtdQuery\Exception\DuplicateKeyException::class)]
#[UsesClass(\ZtdQuery\Schema\ColumnDeclaration::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyMatch::class)]
#[UsesClass(ZtdConfig::class)]
#[UsesClass(\ZtdQuery\Session::class)]
#[UsesClass(\ZtdQuery\Schema\ViewDefinitionSet::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(ShadowTransactions::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(ResultSelectRunner::class)]
#[UsesClass(ResultSet::class)]
#[UsesClass(DatabaseException::class)]
#[UsesClass(RewritePlan::class)]
#[UsesClass(GeneratedKeys::class)]
#[UsesClass(UpdateMutation::class)]
#[UsesClass(InsertMutation::class)]
#[UsesClass(MutationRowIdentity::class)]
#[UsesClass(ForeignKeyDefinition::class)]
#[UsesClass(ForeignKeyViolationException::class)]
#[UsesClass(ReferentialIntegrityEnforcer::class)]
#[UsesClass(MissingPrimaryKeyException::class)]
#[UsesClass(\ZtdQuery\Shadow\CheckConstraintEnforcer::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
#[UsesClass(\ZtdQuery\Exception\Constraint\CheckViolationException::class)]
#[UsesClass(CopyTarget::class)]
#[UsesClass(MissingResultColumnTypeResolver::class)]
#[UsesClass(TransactionStatement::class)]
#[UsesClass(\ZtdQuery\Shadow\ShadowApplication::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\MutationImpact::class)]
#[UsesClass(\ZtdQuery\GenericExecuteResult::class)]
#[UsesClass(\ZtdQuery\Shadow\ShadowSavepoint::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\ConflictSearch::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyCascade::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyEnds::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyIntegrity::class)]
#[UsesClass(\ZtdQuery\Shadow\ParentKeyLookup::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMatch::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMultiset::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\TableTransition::class)]
#[UsesClass(\ZtdQuery\Shadow\TableTransitions::class)]
#[UsesClass(RewriteRefusal::class)]
#[UsesClass(RowPairing::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(ProposalColumns::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(\ZtdQuery\Shadow\Write\WritePolicy::class)]
final class QueryExecutorTest extends TestCase
{
    public function testDisableEnableDisableEnableAndDisable(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new FakeSqlRewriter($shadowStore, $registry);
        $connection = new FakeConnection();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            $rewriter,
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            $connection,
        );

        self::assertTrue($executor->session()->isEnabled());
        self::assertNull($executor->session()->tableDefinition('users'));
        self::assertNull($executor->platform()->copySupport());
        self::assertNull($executor->copyTarget('users', null));
        self::assertNull($executor->platform()->parameterBindingCompiler());
        self::assertInstanceOf(MissingResultColumnTypeResolver::class, $executor->platform()->resultColumnTypeResolver());

        $executor->session()->disable();
        self::assertFalse($executor->session()->isEnabled());

        $executor->session()->enable();
        self::assertTrue($executor->session()->isEnabled());
    }

    public function testTableDefinitionReturnsRegisteredSchemaOrNull(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($shadowStore, $registry),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertSame($definition, $executor->session()->tableDefinition('users'));
        self::assertNull($executor->session()->tableDefinition('missing'));
    }

    public function testParameterBindingCompilerResultColumnTypeResolverParameterBindingCompilerDelegatesCopyTargetsToTheConfiguredPlatformSupport(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $target = new CopyTarget(['public', 'users'], ['id']);
        $copy = self::createStub(CopySupport::class);
        $copy->method('tableName')->willReturnMap([
            ['public.users', 'users'],
            ['missing', 'missing'],
        ]);
        $copy->method('target')->willReturn($target);
        $compiler = self::createStub(ParameterBindingCompiler::class);
        $typeResolver = self::createStub(ResultColumnTypeResolver::class);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($shadowStore, $registry),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
            copySupport: $copy,
            parameterBindingCompiler: $compiler,
            resultColumnTypeResolver: $typeResolver,
        );

        self::assertSame($copy, $executor->platform()->copySupport());
        self::assertSame($target, $executor->copyTarget('public.users', 'id'));
        self::assertNull($executor->copyTarget('missing', null));
        self::assertSame($compiler, $executor->platform()->parameterBindingCompiler());
        self::assertSame($typeResolver, $executor->platform()->resultColumnTypeResolver());
    }

    public function testSplitStatementsUsesPlatformRewriter(): void
    {
        $shadowStore = new ShadowStore();
        $rewriter = new FakeSqlRewriter($shadowStore, new TableDefinitionRegistry());
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            $rewriter,
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
        );

        self::assertSame(
            ['SELECT 1', 'SELECT 2'],
            $executor->splitStatements(' SELECT 1; SELECT 2 '),
        );
    }

    public function testSessionTransactionsRestoreTheSameCatalogUsedByTheRewriter(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], [], []);
        $registry->register('users', $definition);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($shadowStore, $registry),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        $executor->session()->transactions()->begin();
        $registry->unregister('users');
        $executor->session()->transactions()->rollBack();

        self::assertSame($definition, $registry->get('users'));
    }

    public function testMutationFailureIsConvertedToDatabaseException(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($shadowStore, $registry),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
        );
        $plan = new RewritePlan(
            "SELECT 1 AS id, 'Bob' AS name",
            QueryKind::WRITE_SIMULATED,
            new UpdateMutation('users', []),
        );

        try {
            $executor->processExecutedStatement($plan, new FakeStatement([['id' => 1, 'name' => 'Bob']]));
            self::fail('Expected a database exception.');
        } catch (DatabaseException $exception) {
            self::assertSame(0, $exception->getCode());
            self::assertInstanceOf(MissingPrimaryKeyException::class, $exception->getPrevious());
        }
    }

    public function testARowBreakingACheckIsRefusedWhenTheDialectCanTell(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('stock', [['id' => 1, 'qty' => 5]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('stock', new TableDefinition(['id', 'qty'], [], ['id'], ['id'], [], checkConstraints: [new \ZtdQuery\Schema\CheckConstraint('stock_chk_1', 'qty >= 0')]));
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new \Tests\Fake\CheckingRewriter(new FakeSqlRewriter($shadowStore, $registry)),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(['PROBE stock 0' => [['broken' => 0]]]),
            $registry,
        );
        $plan = new RewritePlan('SELECT 1 AS id, -1 AS qty', QueryKind::WRITE_SIMULATED, new UpdateMutation('stock', ['id']));

        try {
            $executor->processExecutedStatement($plan, new FakeStatement([['id' => 1, 'qty' => -1]]));
            self::fail('Expected a database exception.');
        } catch (DatabaseException $exception) {
            self::assertSame('broken stock_chk_1', $exception->getMessage());
            self::assertSame(3819, $exception->getDriverErrorCode());
        }

        self::assertSame([['id' => 1, 'qty' => 5]], $shadowStore->get('stock'));
    }

    public function testForeignKeyFailureRestoresShadowState(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('parents', []);
        $shadowStore->set('children', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('parents', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('children', new TableDefinition(
            ['id', 'parent_id'],
            ['id' => 'INT', 'parent_id' => 'INT'],
            ['id'],
            ['id'],
            [],
            foreignKeys: ['fk_parent' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id'])],
        ));
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($shadowStore, $registry),
            $shadowStore,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );
        $plan = new RewritePlan(
            'SELECT 1 AS id, 999 AS parent_id',
            QueryKind::WRITE_SIMULATED,
            new InsertMutation('children'),
        );

        try {
            $executor->processExecutedStatement($plan, new FakeStatement([['id' => 1, 'parent_id' => 999]]));
            self::fail('Expected a database exception.');
        } catch (DatabaseException $exception) {
            self::assertInstanceOf(ForeignKeyViolationException::class, $exception->getPrevious());
            self::assertSame([], $shadowStore->get('children'));
        }
    }

    public function testIsEnabledFollowsWhatWasAskedFor(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertTrue($executor->session()->isEnabled());

        $executor->session()->disable();

        self::assertFalse($executor->session()->isEnabled());
    }

    public function testDisableStopsZtdWithoutTouchingTheShadow(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        $executor->session()->disable();

        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testShouldExecuteIsFalseOnlyForAPlanNothingIsToBeRunFor(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertTrue($executor->shouldExecute(new RewritePlan('SELECT 1', QueryKind::READ)));
        self::assertFalse($executor->shouldExecute(new RewritePlan('SELECT 1', QueryKind::SKIPPED)));
    }

    public function testNeedsPostProcessingIsTrueForTheKindsThatChangeTheShadow(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertTrue($executor->needsPostProcessing(new RewritePlan('x', QueryKind::WRITE_SIMULATED)));
        self::assertTrue($executor->needsPostProcessing(new RewritePlan('x', QueryKind::DDL_SIMULATED)));
        self::assertFalse($executor->needsPostProcessing(new RewritePlan('x', QueryKind::READ)));
    }

    public function testCreateEmptyWriteResultAnswersASimulatedWriteWithNothingToFetch(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        $result = $executor->createEmptyWriteResult();

        self::assertSame(QueryKind::WRITE_SIMULATED, $result->kind());
        self::assertSame([], $result->fetchAll());
    }

    public function testLastInsertIdIsFalseUntilSomethingHasBeenInserted(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertFalse($executor->session()->lastInsertId());
    }

    public function testTransactionStatementIsNothingForAStatementThatIsNotOne(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertNull($executor->transactionStatement('SELECT 1'));
    }

    public function testCommitTransactionKeepsWhatTheTransactionDid(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        $executor->session()->transactions()->begin();
        $store->set('users', []);
        $executor->session()->transactions()->commit();
        $executor->session()->transactions()->rollBack();

        self::assertSame([], $store->get('users'));
    }

    public function testApplyTransactionStatementDoesWhatTheStatementSays(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        TransactionStatement::begin()->apply($executor->session()->transactions());
        $store->set('users', []);
        TransactionStatement::rollback()->apply($executor->session()->transactions());

        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testCopySupportIsNothingWhereTheDialectHasNoCopy(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertNull($executor->platform()->copySupport());
    }

    public function testCopyTargetIsNothingWhereTheDialectHasNoCopy(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertNull($executor->copyTarget('users', null));
    }

    public function testParameterBindingCompilerIsNothingWhereTheDriverBindsThemItself(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertNull($executor->platform()->parameterBindingCompiler());
    }

    public function testRewriteAnswersThePlanTheRewriterGives(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        $plan = $executor->rewrite('SELECT 1');

        self::assertSame(QueryKind::READ, $plan->kind());
    }

    public function testRewriteRejectsAnInvalidStatementWhateverTheRefusalPolicy(): void
    {
        $rejection = new InvalidStatementException('UPDATE items SET name = 1', 'unknown_column', "Target column 'name' does not exist on 'items'.");
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new \Tests\Fake\ExceptionThrowingRewriter($rejection),
            new ShadowStore(),
            new ResultSelectRunner(),
            new ZtdConfig(UnsupportedSqlBehavior::Ignore, UnknownSchemaBehavior::Passthrough),
            new FakeConnection(),
        );

        try {
            $executor->rewrite('UPDATE items SET name = 1');
            self::fail('The invalid statement was accepted.');
        } catch (DatabaseException $exception) {
            self::assertSame($rejection, $exception->getPrevious());
            self::assertSame($rejection->getMessage(), $exception->getMessage());
        }
    }

    public function testRewriteRejectsADroppedTableWithTheDatabaseErrorWhateverTheUnknownSchemaPolicy(): void
    {
        $rejection = new RemovedTableException('SELECT * FROM items', 'items', "Table 'app.items' doesn't exist", '42S02', 1146);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new \Tests\Fake\ExceptionThrowingRewriter($rejection),
            new ShadowStore(),
            new ResultSelectRunner(),
            new ZtdConfig(UnsupportedSqlBehavior::Ignore, UnknownSchemaBehavior::Passthrough),
            new FakeConnection(),
        );

        try {
            $executor->rewrite('SELECT * FROM items');
            self::fail('The dropped table was read.');
        } catch (DatabaseException $exception) {
            self::assertSame($rejection, $exception->getPrevious());
            self::assertSame("Table 'app.items' doesn't exist", $exception->getMessage());
            self::assertSame(1146, $exception->getDriverErrorCode());
        }
    }

    public function testProcessExecutedStatementReadsAReadStatementStraightBack(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );
        $plan = new RewritePlan('SELECT 1', QueryKind::READ);

        $result = $executor->processExecutedStatement($plan, new FakeStatement([['id' => 1]]));

        self::assertSame([['id' => 1]], $result->fetchAll());
    }

    public function testProcessExecutedStatementReadsTheGeneratedKeysOffTheRowsTheInsertProduced(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], [], identityStrategies: ['id' => IdentityGenerationStrategy::MaxValue]));
        $rewriter = new InsertIdRewriter(new FakeSqlRewriter($store, $registry));
        $executor = \Tests\Fake\QueryExecutorBuilder::create($rewriter, $store, new ResultSelectRunner(), ZtdConfig::default(), new FakeConnection(), registry: $registry);
        $plan = new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, new InsertMutation('users'), generatedKeys: new GeneratedKeys('users', 'id'));

        $result = $executor->processExecutedStatement($plan, new FakeStatement([['id' => 7, '__ztd_generated' => 0], ['id' => 8, '__ztd_generated' => 1]]));

        self::assertSame([['id' => 7], ['id' => 8]], $store->get('users'));
        self::assertSame([['id' => 7], ['id' => 8]], $result->fetchAll());
        self::assertSame([8, '8:2:id'], [$executor->session()->generatedKey(), $executor->session()->lastInsertId()]);
        self::assertSame([[7, false], [8, true]], $rewriter->committed?->keys);
    }

    public function testApplyShadowWritesTheMutationAndAnswersWhatItCameTo(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        $impact = $executor->applyShadow(new InsertMutation('users'), new ResultSet([['id' => 1]], []), 'INSERT');

        self::assertTrue($impact->isInsertLike());
        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testExecStatementAnswersHowManyRowsAReadStatementCameTo(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertSame(0, $executor->execStatement('SELECT 1'));
    }

    public function testRunResultSelectAndApplyShadowReadsBackWhatTheStatementWouldHaveWritten(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );
        $plan = new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, new InsertMutation('users'));

        $rows = $executor->runResultSelectAndApplyShadow(
            $plan,
            static fn (string $sql): FakeStatement => new FakeStatement([['id' => 1]]),
        );

        self::assertSame([['id' => 1]], $rows);
    }

    public function testEnableTurnsZtdBackOn(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );
        $executor->session()->disable();

        $executor->session()->enable();

        self::assertTrue($executor->session()->isEnabled());
    }

    public function testRollBackTransactionPutsTheShadowBackToWhereItBegan(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        $executor->session()->transactions()->begin();
        $store->set('users', []);
        $executor->session()->transactions()->rollBack();

        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testResultColumnTypeResolverAnswersTheOneTheSessionWasBuiltWith(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertInstanceOf(MissingResultColumnTypeResolver::class, $executor->platform()->resultColumnTypeResolver());
    }

    public function testTransactionsAnswersWhatATransactionStatementIsAppliedTo(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        TransactionStatement::begin()->apply($executor->session()->transactions());
        $store->set('users', []);
        TransactionStatement::rollback()->apply($executor->session()->transactions());

        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testPlatformAndSessionKeepReusedDialectStateIsolated(): void
    {
        $platform = new \Tests\Fake\FakePlatform(new \Tests\Fake\FakeSchemaReflector([
            'users' => 'CREATE TABLE users (id INT NOT NULL PRIMARY KEY)',
        ]));
        $first = new QueryExecutor(new FakeConnection(defaultRows: [['id' => 1]]), $platform);
        $second = new QueryExecutor(new FakeConnection(defaultRows: [['id' => 2]]), $platform);
        self::assertSame($platform, $first->platform());
        self::assertSame($platform, $second->platform());
        self::assertNotSame($first->session(), $second->session());
        self::assertNotSame($first->session()->registry(), $second->session()->registry());
        $first->session()->beginTransaction();
        $first->execStatement('INSERT INTO users (id) VALUES (1)');
        $second->execStatement('INSERT INTO users (id) VALUES (2)');
        $first->session()->rollBackTransaction();
        self::assertSame([], $first->session()->store()->get('users'));
        self::assertSame([['id' => 2]], $second->session()->store()->get('users'));
        self::assertSame('2', $second->session()->lastInsertId());
    }

    public function testSessionAcceptsAnExplicitCatalogWithoutReflectingThePhysicalConnection(): void
    {
        $connection = self::createMock(\ZtdQuery\Connection\ConnectionInterface::class);
        $connection->expects(self::never())->method('query');
        $session = new \ZtdQuery\Session();
        $session->registry()->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $session->store()->set('users', [['id' => 7]]);
        $executor = new QueryExecutor($connection, new \Tests\Fake\FakePlatform(), session: $session);
        self::assertSame($session, $executor->session());
        self::assertStringContainsString('7', $executor->rewrite('SELECT * FROM users')->sql());
    }

    public function testSessionReflectionFailurePreventsRewriterConstruction(): void
    {
        $platform = self::createMock(\ZtdQuery\Platform::class);
        $platform->expects(self::once())->method('reflectSchema')->willThrowException(new DatabaseException('catalog unavailable'));
        $platform->expects(self::never())->method('createRewriter');
        $this->expectException(DatabaseException::class);
        new QueryExecutor(new FakeConnection(), $platform);
    }

    public function testRewriteWordsARefusalAsTheRewritersDialectSays(): void
    {
        $refusal = new \ZtdQuery\Exception\DuplicateKeyException('INSERT INTO t VALUES (1)', 't', 'PRIMARY', ['id' => 1]);
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new \Tests\Fake\RefusingDialectRewriter($refusal),
            new ShadowStore(),
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
        );

        try {
            $executor->rewrite('INSERT INTO t VALUES (1)');
            self::fail('The repeated key was accepted.');
        } catch (DatabaseException $exception) {
            self::assertSame($refusal, $exception->getPrevious());
            self::assertEquals(new DatabaseError('23000', 1062, "Duplicate entry '1' for key 't.PRIMARY'"), $exception->databaseError());
        }
    }

    public function testRaisedRefusalAsksTheRewritersDialect(): void
    {
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new \Tests\Fake\RefusingDialectRewriter(new RuntimeException('unused')),
            new ShadowStore(),
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
        );

        self::assertEquals(new DatabaseError('23000', 19, 'raised'), $executor->raisedRefusal('ZTD:raised'));
        self::assertNull($executor->raisedRefusal('no such table: t'));
    }

    public function testRaisedRefusalIsNullForARewriterWithoutADialect(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );

        self::assertNull($executor->raisedRefusal('ZTD:raised'));
    }

    public function testExecStatementFailsAsTheConnectionFailsTheStatementThatReadsBackAWrite(): void
    {
        $connection = new FakeConnection();
        $connection->failOnQuery('SELECT 1 AS id');
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new \Tests\Fake\FixedRewriter(new RewritePlan('SELECT 1 AS id', QueryKind::WRITE_SIMULATED, new InsertMutation('users'))),
            new ShadowStore(),
            new ResultSelectRunner(),
            ZtdConfig::default(),
            $connection,
        );

        self::assertFalse($executor->execStatement('INSERT INTO users VALUES (1)'));
    }

    public function testAssertCommittableRefusesACommitWhileADeferredKeyDanglesAndKeepsTheTransaction(): void
    {
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('parents', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('children', new TableDefinition(['id', 'parent_id'], ['id' => 'INT', 'parent_id' => 'INT'], ['id'], ['id'], [], foreignKeys: [
            'fk_parent' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id'], deferred: true),
        ]));
        $session = new \ZtdQuery\Session($store, $registry);
        $platform = new \Tests\Fake\SwitchedForeignKeysPlatform(new FakeSqlRewriter($store, $registry));
        $platform->enforced = true;
        $executor = new QueryExecutor(new FakeConnection(), $platform, ZtdConfig::default(), $session);
        $executor->assertCommittable();
        $session->beginTransaction();
        $executor->processExecutedStatement(new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, new InsertMutation('children')), new FakeStatement([['id' => 1, 'parent_id' => 99]]));

        $executor->assertCommittable(TransactionStatement::savepoint('a'));
        $refusal = \Tests\Fake\Attempt::of(static fn () => $executor->assertCommittable(TransactionStatement::commit()));

        self::assertInstanceOf(DatabaseException::class, $refusal);
        self::assertInstanceOf(ForeignKeyViolationException::class, $refusal->getPrevious());
        self::assertSame([true, [['id' => 1, 'parent_id' => 99]]], [$session->inTransaction(), $store->get('children')]);
        $store->insert('parents', [['id' => 99]]);
        $executor->assertCommittable();
    }

    public function testRefusedCommitRollsBackOnlyWhereThePlatformsTransactionsAbort(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new FakeSqlRewriter($store, $registry);

        self::assertFalse((new QueryExecutor(new FakeConnection(), new \Tests\Fake\SwitchedForeignKeysPlatform($rewriter), ZtdConfig::default()))->refusedCommitRollsBack());
        self::assertTrue((new QueryExecutor(new FakeConnection(), new \Tests\Fake\AbortingPlatform($rewriter), ZtdConfig::default()))->refusedCommitRollsBack());
    }

    public function testAbortTransactionMarksTheSessionOnlyWhereThePlatformsTransactionsAbort(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new FakeSqlRewriter($store, $registry);
        $aborting = new QueryExecutor(new FakeConnection(), new \Tests\Fake\AbortingPlatform($rewriter), ZtdConfig::default());
        $going = new QueryExecutor(new FakeConnection(), new \Tests\Fake\SwitchedForeignKeysPlatform($rewriter), ZtdConfig::default());
        $aborting->session()->beginTransaction();
        $going->session()->beginTransaction();

        $aborting->abortTransaction();
        $going->abortTransaction();

        self::assertSame([true, false], [$aborting->session()->isTransactionAborted(), $going->session()->isTransactionAborted()]);
    }

    public function testAssertNotAbortedRefusesAllButWhatEndsTheTransactionOrGoesBackToASavepoint(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = new QueryExecutor(new FakeConnection(), new \Tests\Fake\AbortingPlatform(new FakeSqlRewriter($store, $registry)), ZtdConfig::default());
        $executor->assertNotAborted();
        $executor->session()->beginTransaction();
        $executor->abortTransaction();

        $executor->assertNotAborted(TransactionStatement::commit());
        $executor->assertNotAborted(TransactionStatement::rollback());
        $executor->assertNotAborted(TransactionStatement::rollbackTo('s'));
        $refusals = [
            \Tests\Fake\Attempt::of(static fn () => $executor->assertNotAborted())?->getMessage(),
            \Tests\Fake\Attempt::of(static fn () => $executor->assertNotAborted(TransactionStatement::savepoint('s'))) !== null,
        ];

        self::assertSame(['current transaction is aborted, commands ignored until end of transaction block', true], $refusals);
    }

    public function testAssertCommittableLeavesAnAbortedTransactionToBeRolledBack(): void
    {
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('parents', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('children', new TableDefinition(['id', 'parent_id'], ['id' => 'INT', 'parent_id' => 'INT'], ['id'], ['id'], [], foreignKeys: [
            'fk_parent' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id'], deferred: true),
        ]));
        $executor = new QueryExecutor(new FakeConnection(), new \Tests\Fake\AbortingPlatform(new FakeSqlRewriter($store, $registry)), ZtdConfig::default(), new \ZtdQuery\Session($store, $registry));
        $executor->session()->beginTransaction();
        $executor->processExecutedStatement(new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, new InsertMutation('children')), new FakeStatement([['id' => 1, 'parent_id' => 99]]));
        $executor->abortTransaction();

        $executor->assertCommittable(TransactionStatement::commit());

        self::assertTrue($executor->session()->isTransactionAborted());
    }

    public function testAssertNotAbortedRefusesWithTheSqlStateOfAnAbortedTransaction(): void
    {
        $registry = new TableDefinitionRegistry();
        $executor = new QueryExecutor(new FakeConnection(), new \Tests\Fake\AbortingPlatform(new FakeSqlRewriter(new ShadowStore(), $registry)), ZtdConfig::default());
        $executor->session()->beginTransaction();
        $executor->abortTransaction();
        $refusal = \Tests\Fake\Attempt::of(static fn () => $executor->assertNotAborted());

        self::assertInstanceOf(DatabaseException::class, $refusal);
        self::assertEquals(
            new DatabaseError('25P02', null, 'current transaction is aborted, commands ignored until end of transaction block'),
            $refusal->databaseError(),
        );
    }

    public function testReadWriteTakesTheGeneratedKeysAndTheSourcesOfTheValuesOffTheRows(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $executor = \Tests\Fake\QueryExecutorBuilder::create(
            new FakeSqlRewriter($store, $registry),
            $store,
            new ResultSelectRunner(),
            ZtdConfig::default(),
            new FakeConnection(),
            registry: $registry,
        );
        $plan = new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, proposalColumns: new ProposalColumns(['name']));

        [$resultSet, $generated, $proposals] = $executor->readWrite($plan, new ResultSet([['id' => 1, 'name' => null, '__ztd_omitted_name' => 1]], []));

        self::assertSame([['id' => 1, 'name' => null]], $resultSet->rows);
        self::assertNull($generated->first());
        self::assertSame([ValueSource::Omitted], array_map(static fn (ProposedRow $row): ValueSource => $row->source('name'), $proposals ?? []));
    }
}
