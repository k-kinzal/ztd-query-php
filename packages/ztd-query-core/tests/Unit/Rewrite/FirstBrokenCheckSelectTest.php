<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Rewrite\FirstBrokenCheckSelect;
use ZtdQuery\Schema\CheckConstraint;

#[CoversClass(FirstBrokenCheckSelect::class)]
#[UsesClass(CheckConstraint::class)]
final class FirstBrokenCheckSelectTest extends TestCase
{
    public function testSelectAnswersTheKeyOfTheFirstConstraintInEvaluationOrder(): void
    {
        $sql = (new FirstBrokenCheckSelect())->select('"t"', [2 => new CheckConstraint('b', 'x < 9'), 0 => new CheckConstraint('a', 'x > 0')]);

        self::assertSame('SELECT CASE MIN(CASE WHEN NOT (x < 9) THEN 0 WHEN NOT (x > 0) THEN 1 END) WHEN 0 THEN 2 WHEN 1 THEN 0 END FROM "t"', $sql);
    }

    public function testSelectAsksAboutASingleConstraint(): void
    {
        $sql = (new FirstBrokenCheckSelect())->select('`t`', [0 => new CheckConstraint(null, 'qty >= 0')]);

        self::assertSame('SELECT CASE MIN(CASE WHEN NOT (qty >= 0) THEN 0 END) WHEN 0 THEN 0 END FROM `t`', $sql);
    }
}
