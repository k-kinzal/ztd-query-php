<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\QueryScope;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Span;

#[CoversClass(QueryScope::class)]
#[UsesClass(Span::class)]
#[Small]
final class QueryScopeTest extends TestCase
{
    public function testExposesHierarchyAndMetadata(): void
    {
        $scope = new QueryScope(2, 1, QueryScopeKind::CommonTable, new Span(10, 40), 'recent');

        self::assertSame(2, $scope->id);
        self::assertSame(1, $scope->parentId);
        self::assertSame(QueryScopeKind::CommonTable, $scope->kind);
        self::assertSame(10, $scope->span->start);
        self::assertSame('recent', $scope->label);
    }
}
