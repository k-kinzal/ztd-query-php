<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowCounting;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\RowConstraints;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\WritePolicy;

#[CoversClass(WritePolicy::class)]
#[UsesClass(NotNullRequirement::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(RowConstraints::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(NotNullViolationException::class)]
final class WritePolicyTest extends TestCase
{
    public function testRequiringComposesRequirementsWithoutCounting(): void
    {
        $policy = WritePolicy::requiring(new NotNullRequirement(new TableDefinition(['a'], [], [], ['a'], []), 't', 'SQL'));

        self::assertInstanceOf(NotNullViolationException::class, $policy->refusal(new ProposedRow(['a' => null])));
        self::assertNull($policy->counting());
    }

    public function testRefusalIsTheFirstRequirementsRefusal(): void
    {
        $policy = WritePolicy::requiring(
            new NotNullRequirement(new TableDefinition(['a', 'b'], [], [], ['a'], []), 't', 'SQL'),
            new NotNullRequirement(new TableDefinition(['a', 'b'], [], [], ['b'], []), 't', 'SQL'),
        );

        $refusal = $policy->refusal(new ProposedRow(['a' => null, 'b' => null]));

        self::assertInstanceOf(NotNullViolationException::class, $refusal);
        self::assertSame('a', $refusal->getColumnName());
    }

    public function testRefusalIsNullForARowEveryRequirementAdmits(): void
    {
        self::assertNull((new WritePolicy())->refusal(new ProposedRow(['a' => null])));
    }

    public function testCountingIsTheRuleThePolicyWasGiven(): void
    {
        $counting = new FakeRowCounting();

        self::assertSame($counting, (new WritePolicy([], $counting))->counting());
    }
}
