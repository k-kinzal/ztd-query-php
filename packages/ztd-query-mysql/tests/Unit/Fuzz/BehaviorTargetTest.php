<?php

declare(strict_types=1);

namespace Tests\Unit\Fuzz;

use Fuzz\Target\BehaviorTarget;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * The outcome the fuzz behavior target gives ZTD's refusals; no server is needed to name them.
 */
#[CoversNothing]
final class BehaviorTargetTest extends TestCase
{
    public function testRefusalOfWhatZtdNeverSimulatesIsNamedApart(): void
    {
        $target = new BehaviorTarget('mysql:host=127.0.0.1');

        self::assertSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], $target->rejection(DatabaseException::refusing(UnsupportedSqlException::notSimulated('GRANT `name` TO CURRENT_USER'))));
        self::assertSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], $target->rejection(DatabaseException::refusing(new UnsupportedSqlException("LOAD DATA INFILE '/tmp/a' INTO TABLE items", 'LOAD DATA without LOCAL cannot be simulated'))));
    }

    public function testEveryOtherRefusalKeepsItsIdentity(): void
    {
        $target = new BehaviorTarget('mysql:host=127.0.0.1');

        foreach (['Multi-statement', 'Empty or unparseable', 'Cannot analyze', 'Statement type not supported by transformer', 'Unsupported ALTER TABLE operation'] as $category) {
            self::assertNotSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], $target->rejection(DatabaseException::refusing(new UnsupportedSqlException('SELECT 1', $category))), $category);
        }
    }
}
