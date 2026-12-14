<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\MergeClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(DmlBinder::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(MergeClauseBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
final class DmlBinderTest extends TestCase
{
    public function testOutermostSetListsAnswersEachSetListOnce(): void
    {
        $sql = 'MERGE INTO t USING s ON t.id = s.id WHEN MATCHED AND s.a = 1 THEN UPDATE SET a = 1, b = 2, c = 3 WHEN MATCHED THEN UPDATE SET a = 4';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);

        $lists = array_map(
            static fn ($list): string => NameCodec::spanOf($list)->slice($sql),
            DmlBinder::outermostSetLists($stmt),
        );

        self::assertSame(['a = 1, b = 2, c = 3', 'a = 4'], $lists);
    }

    public function testBindInsertRecordsWriteAndReturningShape(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'INSERT INTO users (id) VALUES (1) RETURNING id';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DmlBinder::bindInsert($stmt, $scope, $builder, $sql);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->writeTargets);
        self::assertSame(WriteKind::Insert, $analysis->writeTargets[0]->kind);
        $shape = $analysis->shape;
        self::assertNotNull($shape);
        self::assertSame(['id'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
    }

    public function testBindUpdateRecordsWriteAndColumns(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [
                new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true),
                new ColumnDeclaration('name', TypeHint::unknown(), Nullability::Nullable),
            ],
        );
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = "UPDATE users SET name = 'a' WHERE id = 1";
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DmlBinder::bindUpdate($stmt, $scope, $builder, $sql);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->writeTargets);
        self::assertSame(WriteKind::Update, $analysis->writeTargets[0]->kind);
        self::assertSame(['name'], $analysis->writeTargets[0]->targetColumns);
    }

    public function testBindDeleteRecordsDeleteWrite(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'DELETE FROM users WHERE id = 1';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DmlBinder::bindDelete($stmt, $scope, $builder, $sql);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->writeTargets);
        self::assertSame(WriteKind::Delete, $analysis->writeTargets[0]->kind);
    }

    public function testBindMergeRecordsMergeWrite(): void
    {
        $users = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $src = new TableDeclaration(
            new QualifiedName('public', 'src'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$users, $src], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'MERGE INTO users u USING src s ON u.id = s.id WHEN MATCHED THEN DELETE';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DmlBinder::bindMerge($stmt, $scope, $builder, $sql);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->writeTargets);
        self::assertSame(WriteKind::Merge, $analysis->writeTargets[0]->kind);
    }

    public function testBindInsertRestExtractsTargetColumns(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $visible = new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'INSERT INTO users (id) VALUES (1)';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $cols = DmlBinder::bindInsertRest($stmt, $visible, $scope, $builder, $sql);

        self::assertSame(['id'], $cols);
    }

    public function testBindOnConflictBindsExcludedQualifier(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [
                new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true),
                new ColumnDeclaration('name', TypeHint::unknown(), Nullability::Nullable),
            ],
        );
        $visible = new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = (new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public')))->withRelation($visible);
        $sql = "INSERT INTO users (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name";
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DmlBinder::bindOnConflict($stmt, $visible, $scope, $builder, $sql);

        self::assertFalse($builder->build()->hasErrors());
    }

    public function testBindSetClauseListCollectsAssignedColumns(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('name', TypeHint::unknown(), Nullability::Nullable)],
        );
        $visible = new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = (new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public')))->withRelation($visible);
        $sql = "UPDATE users SET name = 'x'";
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $setList = $tree->find('set_clause_list')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $cols = DmlBinder::bindSetClauseList($setList, $visible, $scope, $builder, $sql);

        self::assertSame(['name'], $cols);
    }

    public function testBindTargetColumnReportsUnknownColumn(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $visible = new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl);
        $builder = new StatementAnalysisBuilder(new Span(0, 7));

        DmlBinder::bindTargetColumn('missing', new Span(0, 7), $visible, $builder);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testResolveOptAliasRelationResolvesTargetWithAlias(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('DELETE FROM users u');
        $relOpt = $tree->find('relation_expr_opt_alias')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, 19));

        [, $visible] = DmlBinder::resolveOptAliasRelation($relOpt, $scope, $builder);

        self::assertSame('u', $visible->alias);
    }

    public function testBindReturningBuildsOutputShape(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $visible = new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = (new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public')))->withRelation($visible);
        $sql = 'DELETE FROM users RETURNING id';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DmlBinder::bindReturning($stmt, $scope, $builder, $sql);
        $shape = $builder->build()->shape;

        self::assertNotNull($shape);
        self::assertSame(['id'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
    }

    public function testCheckInsertGeneratedWritesFlagsNonDefaultAndAllowsDefault(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 't'),
            RelationKind::BaseTable,
            [
                new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true),
                new ColumnDeclaration('gen', TypeHint::unknown(), Nullability::Nullable, generated: true),
            ],
        );
        $visible = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);

        $badSql = 'INSERT INTO t (id, gen) VALUES (1, 2)';
        $badSelect = (new PostgreSqlParser('pg-17.2'))->parse($badSql)->find('SelectStmt')[0];
        $badBuilder = new StatementAnalysisBuilder(new Span(0, strlen($badSql)));
        DmlBinder::checkInsertGeneratedWrites(['id', 'gen'], [new Span(15, 17), new Span(19, 22)], $badSelect, $visible, $badBuilder);
        self::assertTrue($badBuilder->build()->hasErrors());

        $okSql = 'INSERT INTO t (id, gen) VALUES (1, DEFAULT)';
        $okSelect = (new PostgreSqlParser('pg-17.2'))->parse($okSql)->find('SelectStmt')[0];
        $okBuilder = new StatementAnalysisBuilder(new Span(0, strlen($okSql)));
        DmlBinder::checkInsertGeneratedWrites(['id', 'gen'], [new Span(15, 17), new Span(19, 22)], $okSelect, $visible, $okBuilder);
        self::assertFalse($okBuilder->build()->hasErrors());
    }

    public function testIsDefaultNodeDetectsDefaultToken(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('INSERT INTO t (a, b) VALUES (1, DEFAULT)');
        $exprList = $tree->find('expr_list')[0];
        $items = SelectBinder::collectExprList($exprList);

        self::assertFalse(DmlBinder::isDefaultNode(null));
        self::assertFalse(DmlBinder::isDefaultNode($items[0]));
        self::assertTrue(DmlBinder::isDefaultNode($items[1]));
    }

    public function testWholeColumnTargetsSkipsSubscriptAndFieldTargets(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('UPDATE t SET a = 1, arr[1] = 2, (b, "A") = (3, 4)');
        $setList = $tree->find('set_clause_list')[0];

        self::assertSame(['a', 'b', 'A'], DmlBinder::wholeColumnTargets($setList, 'set_target'));
    }
}
