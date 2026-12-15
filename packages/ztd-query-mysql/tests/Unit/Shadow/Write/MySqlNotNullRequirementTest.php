<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Write\ProposedRow;

#[CoversClass(MySqlNotNullRequirement::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(NotNullViolationException::class)]
final class MySqlNotNullRequirementTest extends TestCase
{
    public function testRefusalRefusesANullTheStatementGivesBeforeOneInAColumnItLeavesOut(): void
    {
        $requirement = new MySqlNotNullRequirement(new TableDefinition(['id', 'name', 'score'], [], ['id'], ['id', 'name', 'score'], []), 'users', 'INSERT');

        $given = $requirement->refusal(ProposedRow::omitting(['id' => 1, 'name' => null, 'score' => null], ['name']));
        $leftOut = $requirement->refusal(ProposedRow::omitting(['id' => 1, 'name' => null, 'score' => 5], ['name']));

        self::assertSame(
            [['score', false], ['name', true]],
            [[$given?->getColumnName(), $given?->isOmitted()], [$leftOut?->getColumnName(), $leftOut?->isOmitted()]],
        );
    }

    public function testRefusalTakesTheNotNullColumnsInTheOrderTheTableDeclaresThem(): void
    {
        $requirement = new MySqlNotNullRequirement(new TableDefinition(['a', 'b'], [], [], ['b', 'a'], []), 't', 'SQL');

        self::assertSame('b', $requirement->refusal(new ProposedRow(['a' => null, 'b' => null]))?->getColumnName());
    }

    public function testRefusalIsNullForARowWithoutANullInANotNullColumn(): void
    {
        $requirement = new MySqlNotNullRequirement(new TableDefinition(['a', 'b'], [], [], ['a'], []), 't', 'SQL');

        self::assertSame([null, null], [$requirement->refusal(new ProposedRow(['a' => 1, 'b' => null])), $requirement->refusal(new ProposedRow(['b' => 1]))]);
    }
}
