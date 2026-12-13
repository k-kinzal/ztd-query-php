<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\ResultColumnOrigin;

#[CoversClass(ResultColumnOrigin::class)]
final class ResultColumnOriginTest extends TestCase
{
    public function testOriginNamesTheDatabaseTableAndColumn(): void
    {
        $origin = new ResultColumnOrigin(null, 'users', 'id');

        self::assertNull($origin->database);
        self::assertSame('users', $origin->table);
        self::assertSame('id', $origin->column);
    }
}
