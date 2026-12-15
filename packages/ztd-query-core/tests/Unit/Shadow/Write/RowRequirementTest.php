<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposedRow;

#[CoversNothing]
final class RowRequirementTest extends TestCase
{
    public function testRefusalAnswersForOneRowAtATime(): void
    {
        $requirement = new NotNullRequirement(new TableDefinition(['a'], [], [], ['a'], []), 't', 'SQL');

        $refusals = [$requirement->refusal(new ProposedRow(['a' => 1])), $requirement->refusal(new ProposedRow(['a' => null]))];

        self::assertSame([null, 'a'], [$refusals[0], $refusals[1]?->getColumnName()]);
    }
}
