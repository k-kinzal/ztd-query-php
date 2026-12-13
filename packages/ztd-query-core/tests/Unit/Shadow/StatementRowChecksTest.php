<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\EvaluatedChecks;
use Tests\Fake\EvaluatingCheckDialect;
use Tests\Fake\FakeStatement;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\CheckConstraintEnforcer;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\StatementRowChecks;

#[CoversClass(StatementRowChecks::class)]
#[UsesClass(CheckConstraintEnforcer::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(CheckViolationException::class)]
#[UsesClass(RowSet::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(FakeStatement::class)]
#[UsesClass(EvaluatedChecks::class)]
#[UsesClass(EvaluatingCheckDialect::class)]
final class StatementRowChecksTest extends TestCase
{
    public function testPrepareAsksOnceWhenNoRowBreaksAConstraint(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]);
        $checks = $session->statement();

        $checks->prepare('t', [['qty' => 1], ['qty' => 2], ['qty' => 3], ['qty' => 4]]);

        self::assertSame(['ASK t [{"qty":1},{"qty":2},{"qty":3},{"qty":4}]'], $session->connection->queries);
    }

    public function testPrepareHalvesTheRowsUntilEachRowThatBreaksAConstraintIsAlone(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]);
        $checks = $session->statement();

        $checks->prepare('t', [['qty' => 1], ['qty' => 2], ['qty' => 30], ['qty' => 4]]);

        self::assertSame([
            'ASK t [{"qty":1},{"qty":2},{"qty":30},{"qty":4}]',
            'ASK t [{"qty":1},{"qty":2}]',
            'ASK t [{"qty":30},{"qty":4}]',
            'ASK t [{"qty":30}]',
            'ASK t [{"qty":4}]',
        ], $session->connection->queries);
    }

    public function testPrepareDoesNotAskAgainAboutARowItAnswered(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]);
        $checks = $session->statement();
        $checks->prepare('t', [['qty' => 1], ['qty' => 30]]);
        $asked = count($session->connection->queries);

        $checks->prepare('t', [['qty' => 30], ['qty' => 1]]);
        $refusal = $checks->refusal('t', ['qty' => 30]);

        self::assertCount($asked, $session->connection->queries);
        self::assertSame('broken b', $refusal?->getMessage());
    }

    public function testPrepareAsksNothingAboutATableWithoutEnforcedConstraints(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0', false)]);
        $checks = $session->statement();

        $checks->prepare('t', [['qty' => -1]]);

        self::assertNull($checks->refusal('t', ['qty' => -1]));
        self::assertSame([], $session->connection->queries);
    }

    public function testRefusalAnswersTheFirstConstraintTheRowBreaksInTheOrderTheDatabaseEvaluatesThem(): void
    {
        $refusal = (new EvaluatedChecks([new CheckConstraint('a', 'qty < 0'), new CheckConstraint('b', 'qty > 9')]))->statement()->refusal('t', ['qty' => 5]);

        self::assertInstanceOf(CheckViolationException::class, $refusal);
        self::assertSame('broken a', $refusal->getMessage());
    }

    public function testRefusalIsNullForARowThatKeepsEveryConstraint(): void
    {
        self::assertNull((new EvaluatedChecks([new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]))->statement()->refusal('t', ['qty' => 5]));
    }

    public function testFirstRefusalAnswersForTheFirstRowThatBreaksAConstraintWhateverLaterRowsBreak(): void
    {
        $refusal = (new EvaluatedChecks([new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]))->statement()->firstRefusal('t', [['qty' => 5], ['qty' => 30], ['qty' => -1]], false);

        self::assertSame('broken b', $refusal?->getMessage());
    }

    public function testFirstRefusalSaysWhetherTheStatementChangedTheDeclaration(): void
    {
        $refusal = (new EvaluatedChecks([new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]))->statement()->firstRefusal('t', [['qty' => -1]], true);

        self::assertSame('altered a', $refusal?->getMessage());
    }

    public function testFirstRefusalDescribesTheRowItRefusesWhereTheDatabaseDoes(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0')], describesRows: true);
        $session->store->set('t', [['qty' => 1]]);

        $refusal = $session->statement()->firstRefusal('t', [['qty' => 3], ['qty' => -1]], false);

        self::assertSame('broken a (-1)', $refusal?->getMessage());
        self::assertSame([['qty' => 1]], $session->store->get('t'));
    }

    public function testFirstRefusalDoesNotDescribeARowOfAnAlteredTable(): void
    {
        $refusal = (new EvaluatedChecks([new CheckConstraint('a', 'qty > 0')], describesRows: true))->statement()->firstRefusal('t', [['qty' => -1]], true);

        self::assertSame('altered a', $refusal?->getMessage());
    }

    public function testFailingRowAnswersTheRowAsTheDatabaseDescribesIt(): void
    {
        self::assertSame([null], (new EvaluatedChecks([], describesRows: true))->statement()->failingRow('t', ['qty' => null]));
        self::assertSame(['7'], (new EvaluatedChecks([], describesRows: true))->statement()->failingRow('t', ['qty' => 7]));
    }

    public function testFailingRowIsNullWhereTheRefusalDoesNotDescribeTheRow(): void
    {
        self::assertNull((new EvaluatedChecks([]))->statement()->failingRow('t', ['qty' => 7]));
        self::assertNull((new EvaluatedChecks([]))->statement()->failingRow('u', ['qty' => 7]));
    }

    public function testEnforcedChecksForgetsTheAnswersGivenForConstraintsTheTableNoLongerHas(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]);
        $checks = $session->statement();
        $before = $checks->refusal('t', ['qty' => 5]);
        $session->registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('c', 'qty > 6')]));

        $enforced = array_map(static fn (CheckConstraint $check): ?string => $check->name, $checks->enforcedChecks('t'));
        $after = $checks->refusal('t', ['qty' => 5]);

        self::assertNull($before);
        self::assertSame([0 => 'c'], $enforced);
        self::assertSame('broken c', $after?->getMessage());
    }

    public function testEvaluateAsksNothingAboutNoRows(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0')]);

        $session->statement()->evaluate('t', [new CheckConstraint('a', 'qty > 0')], []);

        self::assertSame([], $session->connection->queries);
    }

    public function testAskPhrasesTheQuestionAsIfTheTableHeldOnlyTheRowsAndLeavesTheSessionAsItWas(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0')]);
        $session->store->set('t', [['qty' => 50]]);

        $broken = $session->statement()->ask('t', [3 => new CheckConstraint('a', 'qty > 0')], [['qty' => -1]]);

        self::assertSame(3, $broken);
        self::assertSame(['ASK t [{"qty":-1}]'], $session->connection->queries);
        self::assertSame([['qty' => 50]], $session->store->get('t'));
    }
}
