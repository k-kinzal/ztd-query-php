<?php

declare(strict_types=1);

namespace Tests\Unit\Compatibility;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\MySqlQueryGuard;
use ZtdQuery\Rewrite\QueryKind;

#[CoversNothing]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClassAliasesTest extends TestCase
{
    public function testFormerGuardNameStillClassifiesSql(): void
    {
        $guard = new MySqlQueryGuard();

        self::assertSame(QueryKind::READ, $guard->classify('SELECT id FROM users'));
    }

    public function testFormerParameterTypeAcceptsTheRelocatedGuardBeforeTheFormerNameIsUsed(): void
    {
        $guard = new \ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard();
        $accept = static fn (MySqlQueryGuard $value): MySqlQueryGuard => $value;

        self::assertSame($guard, $accept($guard));
    }
}
