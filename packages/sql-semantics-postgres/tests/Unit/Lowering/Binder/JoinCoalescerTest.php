<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\JoinCoalescer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(JoinCoalescer::class)]
#[UsesClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
final class JoinCoalescerTest extends TestCase
{
    public function testExtractCoalescedColumnsHandlesNaturalAndUsing(): void
    {
        $catalog = new Catalog([], ['pg_temp', 'public'], false, true, 'public');
        $left = [new VisibleRelation('a', new RowShape([
            new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull),
            new Field('x', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
        ], true))];
        $right = [new VisibleRelation('b', new RowShape([
            new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull),
            new Field('y', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
        ], true))];

        $natural = (new PostgreSqlParser('pg-17.2'))->parse('SELECT * FROM a NATURAL JOIN b')->find('joined_table')[0];
        self::assertSame(['id'], JoinCoalescer::extractCoalescedColumns($natural, null, $left, $right, $catalog, new StatementAnalysisBuilder()));

        $using = (new PostgreSqlParser('pg-17.2'))->parse('SELECT * FROM a JOIN b USING (id)')->find('joined_table')[0];
        $qual = NameCodec::childNode($using, 'join_qual');
        self::assertSame(['id'], JoinCoalescer::extractCoalescedColumns($using, $qual, $left, $right, $catalog, new StatementAnalysisBuilder()));
    }

    public function testSharedColumnsPreservesLeftOrder(): void
    {
        $left = [new VisibleRelation('a', new RowShape([
            new Field('b', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
            new Field('a', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
        ], true))];
        $right = [new VisibleRelation('b', new RowShape([
            new Field('a', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
            new Field('b', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
        ], true))];

        self::assertSame(['b', 'a'], JoinCoalescer::sharedColumns($left, $right));
    }

    public function testAssembleJoinedRelationsPrependsCoalescedAndHidesDuplicates(): void
    {
        $left = [new VisibleRelation('a', new RowShape([
            new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull),
            new Field('x', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
        ], true))];
        $right = [new VisibleRelation('b', new RowShape([
            new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull),
            new Field('y', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
        ], true))];

        $rels = JoinCoalescer::assembleJoinedRelations([], $left, $right, ['id'], false, true, null);

        self::assertCount(3, $rels);
        self::assertSame('id', $rels[0]->shape->fields[0]->name);
        self::assertSame(Nullability::Nullable, $rels[0]->shape->fields[0]->nullability);
        self::assertTrue($rels[1]->isHiddenColumn('id'));
        self::assertTrue($rels[2]->isHiddenColumn('id'));
    }

    public function testFindVisibleFieldSkipsHiddenColumns(): void
    {
        $rel = (new VisibleRelation('a', new RowShape([
            new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull),
            new Field('x', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull),
        ], true)))->withHiddenColumns(['id']);

        self::assertNull(JoinCoalescer::findVisibleField([$rel], 'id'));
        self::assertSame('x', JoinCoalescer::findVisibleField([$rel], 'x')?->name);
    }
}
