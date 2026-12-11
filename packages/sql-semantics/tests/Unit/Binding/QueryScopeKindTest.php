<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\QueryScopeKind;

#[CoversClass(QueryScopeKind::class)]
#[Small]
final class QueryScopeKindTest extends TestCase
{
    public function testCasesExposeScopeKinds(): void
    {
        self::assertSame('root', QueryScopeKind::Root->value);
        self::assertSame('common_table', QueryScopeKind::CommonTable->value);
        self::assertSame('derived_table', QueryScopeKind::DerivedTable->value);
        self::assertSame('subquery', QueryScopeKind::Subquery->value);
        self::assertSame('set_operation_branch', QueryScopeKind::SetOperationBranch->value);
        self::assertSame('view_body', QueryScopeKind::ViewBody->value);
    }
}
