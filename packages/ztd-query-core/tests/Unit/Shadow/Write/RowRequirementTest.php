<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeNullRefusal;
use Tests\Fake\FakeWritePolicy;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversNothing]
final class RowRequirementTest extends TestCase
{
    public function testRefusalOfARequirementRefusesTheRowAWriteProposes(): void
    {
        $mutation = new InsertMutation('t', policy: new FakeWritePolicy([new FakeNullRefusal(new TableDefinition(['a'], [], [], ['a'], []))]));

        $this->expectException(NotNullViolationException::class);

        $mutation->apply(new ShadowStore(), [['a' => 1], ['a' => null]]);
    }
}
