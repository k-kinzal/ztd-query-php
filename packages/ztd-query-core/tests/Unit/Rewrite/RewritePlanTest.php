<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Rewrite\AffectedRowsMode;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\ReturningProjection;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\ResultColumnOrigin;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\Write\ProposalColumns;

#[UsesClass(InsertMutation::class)]
#[UsesClass(GeneratedKeys::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(ReturningProjection::class)]
#[CoversClass(RewritePlan::class)]
#[UsesClass(ResultColumnOrigin::class)]
#[UsesClass(UnsupportedSqlException::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\ConflictSearch::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(ProposalColumns::class)]
#[UsesClass(\ZtdQuery\Shadow\Write\WritePolicy::class)]
final class RewritePlanTest extends TestCase
{
    public function testKindSqlKindPlanHoldsSqlKindAndMutation(): void
    {
        $mutation = new InsertMutation('users');
        $plan = new RewritePlan('SELECT 1', QueryKind::READ, $mutation);

        self::assertSame('SELECT 1', $plan->sql());
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame($mutation, $plan->mutation());
    }

    public function testResultColumnsAnswersTheOriginOfEachResultColumnAndNoneByDefault(): void
    {
        $origin = new ResultColumnOrigin('shop', 'users', 'id');
        $plan = new RewritePlan('SELECT 1', QueryKind::READ, resultColumns: [$origin, null]);

        self::assertSame([$origin, null], $plan->resultColumns());
        self::assertSame([], (new RewritePlan('SELECT 1', QueryKind::READ))->resultColumns());
    }

    public function testGeneratedKeysAnswersTheColumnWhoseKeysTheRowsTellAndNoneByDefault(): void
    {
        $keys = new GeneratedKeys('users', 'id');
        $plan = new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, generatedKeys: $keys);

        self::assertSame($keys, $plan->generatedKeys());
        self::assertNull((new RewritePlan('SELECT 1', QueryKind::READ))->generatedKeys()->column);
    }

    public function testMutationPlanWithoutMutation(): void
    {
        $plan = new RewritePlan('SELECT 1', QueryKind::READ);

        self::assertNull($plan->mutation());
    }

    public function testAffectedRowsModeReturningProjectionAffectedRowsModePlanCarriesReturningAndAffectedRowsMetadata(): void
    {
        $projection = ReturningProjection::fromItems([['source' => 'id', 'output' => null]]);
        $plan = new RewritePlan(
            'SELECT 1 AS id',
            QueryKind::WRITE_SIMULATED,
            new InsertMutation('users'),
            $projection,
            AffectedRowsMode::Matched,
        );

        self::assertSame($projection, $plan->returningProjection());
        self::assertSame(AffectedRowsMode::Matched, $plan->affectedRowsMode());
    }

    public function testSqlKeepsTheStatementThePlanIsFor(): void
    {
        self::assertSame('SELECT 1', (new RewritePlan('SELECT 1', QueryKind::READ))->sql());
    }

    public function testReturningProjectionIsNothingWherePlanCarriesNone(): void
    {
        self::assertNull((new RewritePlan('SELECT 1', QueryKind::READ))->returningProjection());
    }

    public function testRequireMutationAnswersTheMutationTheWriteWasSimulatedAs(): void
    {
        $mutation = new InsertMutation('users');
        $plan = new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, $mutation);

        self::assertSame($mutation, $plan->requireMutation());
    }

    public function testRequireMutationRefusesAPlanThatCarriesNone(): void
    {
        $this->expectException(RuntimeException::class);

        (new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED))->requireMutation();
    }

    public function testProposalColumnsAnswersTheColumnsTheRowsTellAboutAndNoneByDefault(): void
    {
        $columns = new ProposalColumns(['name']);
        $plan = new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, proposalColumns: $columns);

        self::assertSame($columns, $plan->proposalColumns());
        self::assertSame([], (new RewritePlan('SELECT 1', QueryKind::READ))->proposalColumns()->columns);
    }
}
