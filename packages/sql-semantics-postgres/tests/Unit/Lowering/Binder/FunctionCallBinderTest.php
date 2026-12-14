<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FunctionCallBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(FunctionCallBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
final class FunctionCallBinderTest extends TestCase
{
    public function testBindApplicationReturnsArgumentTypes(): void
    {
        $sql = "SELECT f(1, 'a')";
        $app = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('func_application')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $types = FunctionCallBinder::bindApplication($app, $scope, $builder, $sql, null);

        self::assertSame([TypeCategory::Integer, TypeCategory::Text], array_map(static fn (TypeHint $t) => $t->category, $types));
    }

    public function testCatalogNameAcceptsOnlyCatalogSchemas(): void
    {
        $apps = (new PostgreSqlParser('pg-17.2'))->parse('SELECT f(), pg_catalog.g(), app.h()')->find('func_application');

        self::assertSame('f', FunctionCallBinder::catalogName($apps[0]));
        self::assertSame('g', FunctionCallBinder::catalogName($apps[1]));
        self::assertNull(FunctionCallBinder::catalogName($apps[2]));
    }

    public function testArgumentsListsArgumentExpressionsInOrder(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');
        $list = $parser->parse("SELECT f(1, x => 'b', 3)")->find('func_arg_list')[0];

        $args = FunctionCallBinder::arguments($list);

        self::assertSame(['1', "'b'", '3'], array_map(static fn ($arg) => trim($arg->toString()), $args));
        self::assertSame([], FunctionCallBinder::arguments($parser->parse('SELECT 1')->find('target_list')[0]));
    }
}
