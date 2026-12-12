<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Projection\WriteSelect;

#[CoversClass(WriteSelect::class)]
final class WriteSelectTest extends TestCase
{
    public function testHoldsTheSelectAndTheCtesItReads(): void
    {
        $select = new WriteSelect('SELECT `s`.`a` AS `id` FROM `s`', ['`s` (`a`) AS (SELECT 1)']);

        self::assertSame('SELECT `s`.`a` AS `id` FROM `s`', $select->select);
        self::assertSame(['`s` (`a`) AS (SELECT 1)'], $select->ctes);
    }

    public function testReadsNoCtesByDefault(): void
    {
        self::assertSame([], (new WriteSelect('SELECT 1'))->ctes);
    }
}
