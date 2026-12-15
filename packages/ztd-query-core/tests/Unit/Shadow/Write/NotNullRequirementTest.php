<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\RowConstraints;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\ValueSource;

#[CoversClass(NotNullRequirement::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(RowConstraints::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(NotNullViolationException::class)]
final class NotNullRequirementTest extends TestCase
{
    public function testRefusalRefusesANullTheRowGivesAsWritten(): void
    {
        $requirement = new NotNullRequirement(new TableDefinition(['id', 'a'], [], ['id'], ['a'], []), 't', 'SQL');

        $refusal = $requirement->refusal(new ProposedRow(['id' => 1, 'a' => null]));

        self::assertSame([false, 'a'], [$refusal?->isOmitted(), $refusal?->getColumnName()]);
    }

    public function testRefusalRefusesANullInAColumnTheRowLeavesToItsDefaultAsOmitted(): void
    {
        $requirement = new NotNullRequirement(new TableDefinition(['id', 'a'], [], ['id'], ['a'], []), 't', 'SQL');

        $refusal = $requirement->refusal(new ProposedRow(['id' => 1, 'a' => null], ['a' => ValueSource::Omitted]));

        self::assertSame([true, 'a'], [$refusal?->isOmitted(), $refusal?->getColumnName()]);
    }

    public function testRefusalRefusesAGivenNullBeforeAnOmittedOne(): void
    {
        $requirement = new NotNullRequirement(new TableDefinition(['a', 'b'], [], [], ['a', 'b'], []), 't', 'SQL');

        $refusal = $requirement->refusal(new ProposedRow(['a' => null, 'b' => null], ['a' => ValueSource::Omitted]));

        self::assertSame([false, 'b'], [$refusal?->isOmitted(), $refusal?->getColumnName()]);
    }

    public function testRefusalAdmitsARowWithoutNullInANotNullColumn(): void
    {
        $requirement = new NotNullRequirement(new TableDefinition(['id', 'a'], [], ['id'], ['a'], []), 't', 'SQL');

        self::assertNull($requirement->refusal(new ProposedRow(['id' => 1, 'a' => ''])));
    }
}
