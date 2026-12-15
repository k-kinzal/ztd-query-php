<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\EvaluatingCheckDialect;
use Tests\Fake\FakeCheckDialect;
use Tests\Fake\FakeConnection;
use Tests\Fake\FakeSqlRewriter;
use Tests\Fake\InsertIdRewriter;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\CheckConstraintEnforcer;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\ReferentialIntegrityEnforcer;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\Row\RowPairing;
use ZtdQuery\Shadow\ShadowApplication;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\ValueSource;
use ZtdQuery\Shadow\Write\WritePolicy;

#[CoversClass(ShadowApplication::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(ReferentialIntegrityEnforcer::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(InsertMutation::class)]
#[UsesClass(DeleteMutation::class)]
#[UsesClass(MutationImpact::class)]
#[UsesClass(ResultSet::class)]
#[UsesClass(DatabaseException::class)]
#[UsesClass(\ZtdQuery\Exception\DuplicateKeyException::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyConflict::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyMatch::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeySet::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyCascade::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyEnds::class)]
#[UsesClass(\ZtdQuery\Shadow\ForeignKeyIntegrity::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\ConflictSearch::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(\ZtdQuery\Shadow\ParentKeyLookup::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMatch::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMultiset::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\TableTransition::class)]
#[UsesClass(\ZtdQuery\Shadow\TableTransitions::class)]
#[UsesClass(RowPairing::class)]
#[UsesClass(GeneratedKeys::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(CheckConstraintEnforcer::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(CheckViolationException::class)]
#[UsesClass(\Tests\Fake\FakeStatement::class)]
#[UsesClass(\ZtdQuery\Shadow\StatementRowChecks::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Row\RowUpdates::class)]
#[UsesClass(UpdateMutation::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\MutationRowIdentity::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(WritePolicy::class)]
#[UsesClass(NotNullRequirement::class)]
#[UsesClass(NotNullViolationException::class)]
final class ShadowApplicationTest extends TestCase
{
    public function testApplyWritesTheRowsAMutationDescribesIntoTheShadow(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
        );

        $application->apply(new InsertMutation('users'), new ResultSet([['id' => 1]], []), 'INSERT');

        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testApplyAnswersWhatTheStatementCameTo(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
        );

        $impact = $application->apply(new InsertMutation('users'), new ResultSet([['id' => 1]], []), 'INSERT');

        self::assertTrue($impact->isInsertLike());
    }

    public function testApplyLeavesTheShadowAsItWasWhenTheStatementIsRefused(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], ['id'], ['PRIMARY' => ['id']]));
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
        );

        try {
            $application->apply(
                new InsertMutation('users', ['id'], false, $registry->get('users'), 'INSERT', true),
                new ResultSet([['id' => 1]], []),
                'INSERT',
            );
        } catch (DatabaseException) {
            self::assertSame([['id' => 1]], $store->get('users'));

            return;
        }

        self::fail('Inserting a duplicate key was expected to be refused.');
    }

    public function testApplyRefusesARowBreakingACheckAndLeavesTheShadowAsItWas(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['qty' => 5]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('t_chk_1', 'qty >= 0')]));
        $connection = new FakeConnection(['PROBE t 0' => [['broken' => 0]]]);
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
            new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection),
        );

        try {
            $application->apply(new InsertMutation('t'), new ResultSet([['qty' => -1]], []), 'INSERT INTO t VALUES (-1)');
            self::fail('The row breaking the check was kept.');
        } catch (DatabaseException $refusal) {
            self::assertSame('broken t_chk_1', $refusal->getMessage());
            self::assertSame(3819, $refusal->getDriverErrorCode());
            self::assertInstanceOf(CheckViolationException::class, $refusal->getPrevious());
        }

        self::assertSame([['qty' => 5]], $store->get('t'));
    }

    public function testApplyRefusesTheFirstRowThatBreaksACheckWhateverALaterRowBreaks(): void
    {
        $store = new ShadowStore();
        $store->set('t', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'qty'], [], ['id'], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]));
        $connection = new FakeConnection();
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
            new CheckConstraintEnforcer($store, $registry, new EvaluatingCheckDialect($store, $connection), $connection),
        );

        try {
            $application->apply(new InsertMutation('t'), new ResultSet([['id' => 1, 'qty' => 30], ['id' => 2, 'qty' => -1]], []), 'INSERT');
            self::fail('The rows breaking the checks were kept.');
        } catch (DatabaseException $refusal) {
            self::assertSame('broken b', $refusal->getMessage());
        }

        self::assertSame([], $store->get('t'));
    }

    public function testWriteHandsTheRowChecksToAMutationThatAsksAboutItsRows(): void
    {
        $store = new ShadowStore();
        $store->set('t', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0')]));
        $connection = new FakeConnection();
        $enforcer = new CheckConstraintEnforcer($store, $registry, new EvaluatingCheckDialect($store, $connection), $connection);
        $application = new ShadowApplication($store, new ReferentialIntegrityEnforcer($registry), $registry, new FakeSqlRewriter($store, $registry), $enforcer);

        $this->expectException(CheckViolationException::class);

        $application->write(new InsertMutation('t'), new ResultSet([['qty' => -1]], []), $enforcer->forStatement('INSERT'));
    }

    public function testApplyAsksOnceAboutRowsThatKeepEveryCheck(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'qty' => 1], ['id' => 2, 'qty' => 2]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'qty'], [], ['id'], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0')]));
        $connection = new FakeConnection();
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
            new CheckConstraintEnforcer($store, $registry, new EvaluatingCheckDialect($store, $connection), $connection),
        );

        $application->apply(new UpdateMutation('t', ['id'], $registry->get('t'), 'UPDATE', true), new ResultSet([['id' => 1, 'qty' => 5], ['id' => 2, 'qty' => 6]], []), 'UPDATE');

        self::assertSame([['id' => 1, 'qty' => 5], ['id' => 2, 'qty' => 6]], $store->get('t'));
        self::assertSame(['ASK t [{"id":1,"qty":5},{"id":2,"qty":6}]'], $connection->queries);
    }

    public function testApplyTakesBackWhatTheStatementDeclaredWhenItIsRefused(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['qty' => 5]]);
        $registry = new TableDefinitionRegistry();
        $before = new TableDefinition(['qty'], [], [], [], []);
        $registry->register('t', $before);
        $connection = new FakeConnection(['PROBE t 0' => [['broken' => 0]]]);
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
            new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection),
        );
        $mutation = new class ($registry) implements \ZtdQuery\Shadow\Mutation\ShadowMutation {
            public function __construct(private readonly TableDefinitionRegistry $registry)
            {
            }

            public function apply(ShadowStore $store, array $rows): void
            {
                $this->registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('t_chk_1', 'qty > 9')]));
            }

            public function tableName(): string
            {
                return 't';
            }
        };

        try {
            $application->apply($mutation, new ResultSet([], []), 'ALTER TABLE t ADD CHECK (qty > 9)');
            self::fail('The check the rows break was added.');
        } catch (DatabaseException $refusal) {
            self::assertSame('altered t_chk_1', $refusal->getMessage());
        }

        self::assertSame($before, $registry->get('t'));
    }

    public function testApplyLeavesTheShadowAsItWasWhenTheDatabaseCannotCheckTheRows(): void
    {
        $store = new ShadowStore();
        $store->set('t', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('t_chk_1', 'qty >= 0')]));
        $connection = new FakeConnection();
        $connection->failOnQuery('PROBE t 0');
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
            new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection),
        );

        try {
            $application->apply(new InsertMutation('t'), new ResultSet([['qty' => 1]], []), 'INSERT INTO t VALUES (1)');
            self::fail('The rows were kept unchecked.');
        } catch (DatabaseException $failure) {
            self::assertNull($failure->getPrevious());
        }

        self::assertSame([], $store->get('t'));
    }

    public function testLastInsertIdOfAnswersTheIdentityTheTableSaysIsNumbered(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(
            ['id'],
            [],
            ['id'],
            [],
            [],
            identityStrategies: ['id' => IdentityGenerationStrategy::MaxValue],
        ));
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
        );
        $mutation = new InsertMutation('users');
        $impact = $application->apply($mutation, new ResultSet([['id' => 7]], []), 'INSERT');

        self::assertSame('7', $application->lastInsertIdOf($mutation, $impact));
    }

    public function testLastInsertIdOfFallsBackToASingleColumnKey(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
        );
        $mutation = new InsertMutation('users');
        $impact = $application->apply($mutation, new ResultSet([['id' => 7]], []), 'INSERT');

        self::assertSame('7', $application->lastInsertIdOf($mutation, $impact));
    }

    public function testLastInsertIdOfIsNothingForAStatementThatInsertedNothing(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
        );
        $mutation = new DeleteMutation('users', ['id']);
        $impact = $application->apply($mutation, new ResultSet([['id' => 1]], []), 'DELETE');

        self::assertNull($application->lastInsertIdOf($mutation, $impact));
    }

    public function testLastInsertIdOfIsNothingWhereNoColumnIsNumbered(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['a', 'b'], [], ['a', 'b'], [], []));
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new FakeSqlRewriter($store, $registry),
        );
        $mutation = new InsertMutation('users');
        $impact = $application->apply($mutation, new ResultSet([['a' => 1, 'b' => 2]], []), 'INSERT');

        self::assertNull($application->lastInsertIdOf($mutation, $impact));
    }

    public function testLastInsertIdOfAsksTheDialectOfTheRewriterWithTheKeyTheStatementGenerated(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(
            ['id'],
            [],
            ['id'],
            [],
            [],
            identityStrategies: ['id' => IdentityGenerationStrategy::MaxValue],
        ));
        $application = new ShadowApplication(
            $store,
            new ReferentialIntegrityEnforcer($registry),
            $registry,
            new InsertIdRewriter(new FakeSqlRewriter($store, $registry)),
        );
        $mutation = new InsertMutation('users');
        $impact = $application->apply($mutation, new ResultSet([['id' => 2], ['id' => 3]], []), 'INSERT');

        self::assertSame('2:2:id', $application->lastInsertIdOf($mutation, $impact, 2));
    }

    public function testApplyCommitsTheStateOfTheRewriterWithTheKeysTheRowsHold(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);
        $registry = new TableDefinitionRegistry();
        $rewriter = new InsertIdRewriter(new FakeSqlRewriter($store, $registry));
        $application = new ShadowApplication($store, new ReferentialIntegrityEnforcer($registry), $registry, $rewriter);
        $keys = new GeneratedKeys('users', 'id', 2, [[2, true], [3, true]]);

        $application->apply(new InsertMutation('users'), new ResultSet([['id' => 2], ['id' => 3]], []), 'INSERT', $keys);

        self::assertSame($keys, $rewriter->committed);
    }

    public function testWriteHandsTheProposedRowsToAMutationThatDecidesThem(): void
    {
        $store = new ShadowStore();
        $store->set('t', []);
        $registry = new TableDefinitionRegistry();
        $application = new ShadowApplication($store, new ReferentialIntegrityEnforcer($registry), $registry, new FakeSqlRewriter($store, $registry));
        $mutation = new InsertMutation('t', tableDefinition: new TableDefinition(['id', 'name'], [], ['id'], ['name'], []), sql: 'INSERT', validateConstraints: true);

        $this->expectException(NotNullViolationException::class);

        $application->write($mutation, new ResultSet([['id' => 1, 'name' => null]], []), null, [new ProposedRow(['id' => 1, 'name' => null], ['name' => ValueSource::Omitted])]);
    }
}
