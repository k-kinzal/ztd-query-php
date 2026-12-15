<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowChecks;
use Tests\Fake\FakeRowCounting;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Upsert\UpsertOperator;
use ZtdQuery\Shadow\Mutation\UpsertColumnSource;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertExpressionKind;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\ValueSource;
use ZtdQuery\Shadow\Write\WritePolicy;

#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(NotNullViolationException::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(CandidateKeyConflict::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(UpsertExpression::class)]
#[CoversClass(InsertMutation::class)]
#[UsesClass(NotNullRequirement::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(WritePolicy::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyMatch::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\ConflictSearch::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Upsert\UpsertColumn::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Upsert\UpsertComparison::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Upsert\UpsertNumber::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Upsert\UpsertTruth::class)]
#[UsesClass(UpsertOperator::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Upsert\UpsertLiteral::class)]
#[UsesClass(\ZtdQuery\Exception\Constraint\CheckViolationException::class)]
final class InsertMutationTest extends TestCase
{
    public function testTableNameApplyAppendsRows(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        $mutation = new InsertMutation('users');
        $mutation->apply($store, [['id' => 2]]);

        self::assertSame([['id' => 1], ['id' => 2]], $store->get('users'));
        self::assertSame('users', $mutation->tableName());
    }

    public function testInsertIgnoreSkipsDuplicates(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);

        $mutation = new InsertMutation('users', ['id'], true);
        $mutation->apply($store, [['id' => 1, 'name' => 'Bob'], ['id' => 2, 'name' => 'Carol']]);

        self::assertCount(2, $store->get('users'));
        self::assertSame('Alice', $store->get('users')[0]['name']);
        self::assertSame('Carol', $store->get('users')[1]['name']);
    }

    public function testInsertIgnoreSkipsUniqueKeyConflict(): void
    {
        $definition = new TableDefinition(
            ['id', 'email'],
            ['id' => 'INT', 'email' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            ['users_email' => ['email']],
        );
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'email' => 'alice@example.com']]);

        $mutation = new InsertMutation(
            'users',
            ['id'],
            true,
            candidateKeys: $definition->candidateKeys(),
        );
        $mutation->apply($store, [
            ['id' => 2, 'email' => 'alice@example.com'],
            ['id' => 3, 'email' => 'bob@example.com'],
        ]);

        self::assertSame([
            ['id' => 1, 'email' => 'alice@example.com'],
            ['id' => 3, 'email' => 'bob@example.com'],
        ], $store->get('users'));
    }

    public function testValidatePrimaryKeyDuplicateThrowsException(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            [],
        );

        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);

        $mutation = new InsertMutation(
            'users',
            ['id'],
            false,
            $tableDefinition,
            'INSERT INTO users (id, name) VALUES (1, "Bob")',
            true
        );

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessage("Duplicate entry '1' for key 'PRIMARY'");

        $mutation->apply($store, [['id' => 1, 'name' => 'Bob']]);
    }

    public function testValidateNotNullThrowsException(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id', 'name'],
            [],
        );

        $store = new ShadowStore();

        $mutation = new InsertMutation(
            'users',
            ['id'],
            false,
            $tableDefinition,
            'INSERT INTO users (id, name) VALUES (1, NULL)',
            true
        );

        $this->expectException(NotNullViolationException::class);
        $this->expectExceptionMessage("Column 'name' in table 'users' cannot be NULL");

        $mutation->apply($store, [['id' => 1, 'name' => null]]);
    }

    public function testValidateUniqueThrowsException(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'email'],
            ['id' => 'INT', 'email' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            ['email_UNIQUE' => ['email']],
        );

        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'email' => 'alice@example.com']]);

        $mutation = new InsertMutation(
            'users',
            ['id'],
            false,
            $tableDefinition,
            'INSERT INTO users (id, email) VALUES (2, "alice@example.com")',
            true
        );

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessageMatches("/Duplicate entry.*alice@example.com.*for key 'email_UNIQUE'/");

        $mutation->apply($store, [['id' => 2, 'email' => 'alice@example.com']]);
    }

    public function testValidationDisabledByDefaultAllowsDuplicates(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id', 'name'],
            [],
        );

        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);

        $mutation = new InsertMutation('users', ['id'], false, $tableDefinition);
        $mutation->apply($store, [['id' => 1, 'name' => null]]);

        self::assertCount(2, $store->get('users'));
    }

    public function testUniqueConstraintAllowsNull(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'email'],
            ['id' => 'INT', 'email' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            ['email_UNIQUE' => ['email']],
        );

        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'email' => null]]);

        $mutation = new InsertMutation(
            'users',
            ['id'],
            false,
            $tableDefinition,
            'INSERT INTO users (id, email) VALUES (2, NULL)',
            true
        );

        $mutation->apply($store, [['id' => 2, 'email' => null]]);

        self::assertCount(2, $store->get('users'));
    }

    public function testApplyInsertsMultipleRows(): void
    {
        $store = new ShadowStore();
        $store->set('users', []);

        $mutation = new InsertMutation('users');
        $mutation->apply($store, [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
            ['id' => 3, 'name' => 'Carol'],
        ]);

        self::assertCount(3, $store->get('users'));
    }

    public function testApplyWithCompositePrimaryKey(): void
    {
        $store = new ShadowStore();
        $store->set('order_items', [
            ['order_id' => 1, 'product_id' => 100, 'quantity' => 1],
        ]);

        $mutation = new InsertMutation('order_items', ['order_id', 'product_id'], true);
        $mutation->apply($store, [
            ['order_id' => 1, 'product_id' => 100, 'quantity' => 5],
            ['order_id' => 1, 'product_id' => 200, 'quantity' => 2],
        ]);

        self::assertCount(2, $store->get('order_items'));
        self::assertSame(1, $store->get('order_items')[0]['quantity']);
    }

    public function testApplyInsertsToEmptyTable(): void
    {
        $store = new ShadowStore();
        $store->ensure('users');

        $mutation = new InsertMutation('users');
        $mutation->apply($store, [['id' => 1, 'name' => 'Alice']]);

        self::assertCount(1, $store->get('users'));
        self::assertSame('Alice', $store->get('users')[0]['name']);
    }

    public function testInsertIgnoreUsesPartialConflictPredicate(): void
    {
        $store = new ShadowStore();
        $store->set('users', [[
            'email' => 'alice@example.com',
            'status' => 'inactive',
        ]]);
        $mutation = new InsertMutation(
            'users',
            ignore: true,
            candidateKeys: CandidateKeySet::fromSchema([], ['users_active_email' => ['email']]),
            conflictPredicate: UpsertExpression::binary(
                UpsertExpressionKind::Equal,
                UpsertExpression::column(UpsertColumnSource::Existing, 'status'),
                UpsertExpression::literal('active'),
            ),
        );

        $mutation->apply($store, [
            ['email' => 'alice@example.com', 'status' => 'active'],
            ['email' => 'alice@example.com', 'status' => 'active'],
            ['email' => 'alice@example.com', 'status' => 'inactive'],
        ]);

        self::assertSame([
            ['email' => 'alice@example.com', 'status' => 'inactive'],
            ['email' => 'alice@example.com', 'status' => 'active'],
            ['email' => 'alice@example.com', 'status' => 'inactive'],
        ], $store->get('users'));
    }

    public function testApplyIgnoringOnlyTheConflictTargetStillRefusesARowThatRepeatsAnotherKey(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'code' => 'A']]);
        $definition = new TableDefinition(['id', 'code'], [], ['id'], ['id', 'code'], ['code_UNIQUE' => ['code']]);
        $mutation = new InsertMutation('t', ['id'], true, $definition, 'INSERT INTO t VALUES (1, \'Z\'), (2, \'A\') ON CONFLICT (id) DO NOTHING', true, CandidateKeySet::fromSchema(['id']));

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessage("Duplicate entry ''A'' for key 'code_UNIQUE' in table 't'.");

        $mutation->apply($store, [['id' => 1, 'code' => 'Z'], ['id' => 2, 'code' => 'A']]);
    }

    public function testApplyIgnoringOnlyTheConflictTargetSkipsARowThatConflictsOnIt(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'code' => 'A']]);
        $definition = new TableDefinition(['id', 'code'], [], ['id'], ['id', 'code'], ['code_UNIQUE' => ['code']]);
        $mutation = new InsertMutation('t', ['id'], true, $definition, 'INSERT INTO t VALUES (1, \'A\'), (2, \'B\') ON CONFLICT (id) DO NOTHING', true, CandidateKeySet::fromSchema(['id']));

        $mutation->apply($store, [['id' => 1, 'code' => 'A'], ['id' => 2, 'code' => 'B']]);

        self::assertSame([['id' => 1, 'code' => 'A'], ['id' => 2, 'code' => 'B']], $store->get('t'));
    }

    public function testCheckRowsWithAsksAboutEveryRowTogetherBeforeWritingAny(): void
    {
        $checks = new FakeRowChecks();
        $mutation = new InsertMutation('t');
        $mutation->checkRowsWith($checks);

        $mutation->apply(new ShadowStore(), [['id' => 1], ['id' => 2]]);

        self::assertSame([['t', [['id' => 1], ['id' => 2]]]], $checks->prepared);
        self::assertSame([['id' => 1], ['id' => 2]], $checks->asked);
    }

    public function testApplyRefusesARowThatBreaksACheckBeforeLookingAtItsKey(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1]]);
        $mutation = new InsertMutation('t', ['id'], false, new TableDefinition(['id', 'a'], [], ['id'], ['a'], []), 'SQL', true);
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 1, 'a' => -1]]));

        $this->expectExceptionMessage('broken c');

        $mutation->apply($store, [['id' => 1, 'a' => -1]]);
    }

    public function testApplyRefusesTheFirstRowWhateverALaterRowBreaks(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1]]);
        $mutation = new InsertMutation('t', ['id'], false, new TableDefinition(['id', 'a'], [], ['id'], ['a'], []), 'SQL', true);
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 2, 'a' => -1]]));

        $this->expectExceptionMessage('broken c');

        $mutation->apply($store, [['id' => 2, 'a' => -1], ['id' => 3, 'a' => null], ['id' => 1, 'a' => 1]]);
    }

    public function testApplyRefusesANullBeforeACheckTheSameRowBreaks(): void
    {
        $mutation = new InsertMutation('t', ['id'], false, new TableDefinition(['id', 'a'], [], ['id'], ['a'], []), 'SQL', true);
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 2, 'a' => null]]));

        $this->expectException(NotNullViolationException::class);

        $mutation->apply(new ShadowStore(), [['id' => 2, 'a' => null]]);
    }

    public function testApplyRefusesARowThatBreaksACheckEvenWhenTheStatementIgnoresItsConflict(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1]]);
        $mutation = new InsertMutation('t', ['id'], true, new TableDefinition(['id'], [], ['id'], [], []), 'SQL', true);
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 1]]));

        $this->expectExceptionMessage('broken c');

        $mutation->apply($store, [['id' => 1]]);
    }

    public function testApplyLeavesOutTheRowsAStatementThatIgnoresThemWouldRefuse(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1]]);
        $mutation = new InsertMutation('t', ['id'], true, new TableDefinition(['id', 'a'], [], ['id'], ['a'], []), 'SQL', true, leavesOutBrokenRows: true);
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 2, 'a' => -1]]));

        $mutation->apply($store, [['id' => 2, 'a' => -1], ['id' => 3, 'a' => null], ['id' => 1, 'a' => 5], ['id' => 2, 'a' => 2]]);

        self::assertSame([['id' => 1, 'a' => 1], ['id' => 2, 'a' => 2]], $store->get('t'));
    }

    public function testApplyLeavesOutARowRepeatingAKeyTheConflictIsNotFoundByWhenTheStatementIgnoresBrokenRows(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'u' => 1]]);
        $definition = new TableDefinition(['id', 'u'], [], ['id'], [], ['u_UNIQUE' => ['u']]);
        $mutation = new InsertMutation('t', ['id'], true, $definition, 'SQL', true, CandidateKeySet::fromSchema(['id']), leavesOutBrokenRows: true);

        $mutation->apply($store, [['id' => 2, 'u' => 1], ['id' => 3, 'u' => 3]]);

        self::assertSame([['id' => 1, 'u' => 1], ['id' => 3, 'u' => 3]], $store->get('t'));
    }

    public function testRefusalAnswersANullThenACheckThenAKey(): void
    {
        $definition = new TableDefinition(['id', 'a'], [], ['id'], ['a'], []);
        $mutation = new InsertMutation('t', ['id'], false, $definition, 'SQL', true);
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 1, 'a' => null], ['id' => 1, 'a' => -1]]));
        $conflict = CandidateKeySet::fromSchema(['id'])->findConflict(['id' => 1, 'a' => -1], [['id' => 1, 'a' => 1]]);

        self::assertInstanceOf(NotNullViolationException::class, $mutation->refusal(new ProposedRow(['id' => 1, 'a' => null]), $conflict, [['id' => 1, 'a' => 1]]));
        self::assertSame('broken c', $mutation->refusal(new ProposedRow(['id' => 1, 'a' => -1]), $conflict, [['id' => 1, 'a' => 1]])?->getMessage());
        self::assertInstanceOf(DuplicateKeyException::class, $mutation->refusal(new ProposedRow(['id' => 1, 'a' => 2]), $conflict, [['id' => 1, 'a' => 1]]));
        self::assertNull($mutation->refusal(new ProposedRow(['id' => 2, 'a' => 2]), null, [['id' => 1, 'a' => 1]]));
    }

    public function testRefusalDoesNotRefuseACollisionTheStatementIgnores(): void
    {
        $mutation = new InsertMutation('t', ['id'], true, new TableDefinition(['id'], [], ['id'], [], []), 'SQL', true);
        $conflict = CandidateKeySet::fromSchema(['id'])->findConflict(['id' => 1], [['id' => 1]]);

        self::assertNull($mutation->refusal(new ProposedRow(['id' => 1]), $conflict, [['id' => 1]]));
    }

    public function testRefusalRefusesANullTheStatementWritesBeforeOneInAColumnItLeftOut(): void
    {
        $definition = new TableDefinition(['id', 'name', 'score'], [], ['id'], ['id', 'name', 'score'], []);
        $mutation = new InsertMutation('t', tableDefinition: $definition, sql: 'INSERT', validateConstraints: true);

        $written = $mutation->refusal(ProposedRow::omitting(['id' => 1, 'name' => null, 'score' => null], ['name']), null, []);
        $leftOut = $mutation->refusal(ProposedRow::omitting(['id' => 1, 'name' => null, 'score' => 5], ['name']), null, []);

        self::assertInstanceOf(NotNullViolationException::class, $written);
        self::assertSame(['score', false], [$written->getColumnName(), $written->isOmitted()]);
        self::assertInstanceOf(NotNullViolationException::class, $leftOut);
        self::assertSame(['name', true], [$leftOut->getColumnName(), $leftOut->isOmitted()]);
    }

    public function testApplyProposalsRefusesARowThatLeavesANotNullColumnNull(): void
    {
        $definition = new TableDefinition(['id', 'name'], [], ['id'], ['name'], []);
        $mutation = new InsertMutation('t', tableDefinition: $definition, sql: 'INSERT', validateConstraints: true);

        $this->expectException(NotNullViolationException::class);

        $mutation->applyProposals(new ShadowStore(), [
            new ProposedRow(['id' => 1, 'name' => 'a'], ['name' => ValueSource::Given]),
            new ProposedRow(['id' => 2, 'name' => null], ['name' => ValueSource::Omitted]),
        ]);
    }

    public function testApplyProposalsWritesTheRowsThePolicyAdmits(): void
    {
        $store = new ShadowStore();
        $policy = new WritePolicy([new NotNullRequirement(new TableDefinition(['id'], [], ['id'], ['id'], []), 't', 'SQL')]);
        $mutation = new InsertMutation('t', ['id'], policy: $policy);

        $mutation->applyProposals($store, [new ProposedRow(['id' => 1]), new ProposedRow(['id' => 2])]);

        self::assertSame([['id' => 1], ['id' => 2]], $store->get('t'));
    }

    public function testAffectedRowsIsWhatThePolicyCountsForEachInsertedRow(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1]]);
        $mutation = new InsertMutation('t', ['id'], true, policy: new WritePolicy([], new FakeRowCounting()));

        $mutation->apply($store, [['id' => 1], ['id' => 2], ['id' => 3]]);

        self::assertSame(20, $mutation->affectedRows());
    }

    public function testAffectedRowsIsNullWhenThePolicyDoesNotCount(): void
    {
        $mutation = new InsertMutation('t');

        $mutation->apply(new ShadowStore(), [['id' => 1]]);

        self::assertNull($mutation->affectedRows());
    }
}
