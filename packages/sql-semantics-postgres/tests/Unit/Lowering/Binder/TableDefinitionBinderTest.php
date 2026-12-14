<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;

#[CoversClass(TableDefinitionBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
final class TableDefinitionBinderTest extends TestCase
{
    public function testExtractColumnsHandlesPrimaryKeyAndGenerated(): void
    {
        $sql = 'CREATE TABLE t (id INT, name TEXT NOT NULL, full_name TEXT GENERATED ALWAYS AS (name) STORED, PRIMARY KEY (id))';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $create = $tree->find('CreateStmt')[0];
        $cols = TableDefinitionBinder::extractColumns($create);

        self::assertCount(3, $cols);
        self::assertTrue($cols[0]->primaryKey);
        self::assertSame(Nullability::NonNull, $cols[0]->nullability);
        self::assertSame(TypeCategory::Text, $cols[1]->type->category);
        self::assertTrue($cols[2]->generated);
    }

    public function testExtractColumnDefExtractsSingleColumn(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('CREATE TABLE t (age INTEGER NOT NULL)');
        $colDef = $tree->find('columnDef')[0];
        $col = TableDefinitionBinder::extractColumnDef($colDef);

        self::assertNotNull($col);
        self::assertSame('age', $col->name);
        self::assertSame(Nullability::NonNull, $col->nullability);
    }

    public function testExtractDefinitionIncludesConstraintsAndSerial(): void
    {
        $sql = 'CREATE TABLE t (id BIGSERIAL PRIMARY KEY, email TEXT UNIQUE, parent_id INT REFERENCES p(id), CHECK (id > 0))';
        $create = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('CreateStmt')[0];
        $def = TableDefinitionBinder::extractDefinition($create, $sql);

        self::assertSame(['id'], $def['primaryKey']);
        self::assertTrue($def['columns'][0]->autoIncrement);
        self::assertTrue($def['columns'][0]->hasDefault);
        self::assertCount(1, $def['uniques']);
        self::assertCount(1, $def['foreignKeys']);
        self::assertCount(1, $def['checks']);
    }

    public function testBuildColumnDeclarationAppliesSerialAndTablePk(): void
    {
        $sql = 'CREATE TABLE t (id SERIAL)';
        $colDef = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('columnDef')[0];
        $state = [
            'notNull' => false,
            'primaryKey' => false,
            'unique' => false,
            'hasDefault' => false,
            'defaultExpression' => null,
            'defaultSpan' => null,
            'autoIncrement' => false,
            'generated' => false,
            'generatedExpression' => null,
            'generatedSpan' => null,
            'generatedStorage' => null,
            'uniques' => [],
            'foreignKeys' => [],
            'checks' => [],
        ];
        $col = TableDefinitionBinder::buildColumnDeclaration($colDef, 'id', $state, ['id']);

        self::assertTrue($col->primaryKey);
        self::assertTrue($col->autoIncrement);
        self::assertSame(Nullability::NonNull, $col->nullability);
    }

    public function testBindTableExpressionsBindsChecksGeneratedColumnsAndReferences(): void
    {
        $sql = 'CREATE TABLE child (id INT, parent INT REFERENCES child (id), owner INT REFERENCES users (id), g INT GENERATED ALWAYS AS (id * 2) STORED, CHECK (owner > 0))';
        $create = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('CreateStmt')[0];
        $decl = new TableDeclaration(new QualifiedName(null, 'child'), RelationKind::BaseTable, TableDefinitionBinder::extractColumns($create, $sql), true);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        TableDefinitionBinder::bindTableExpressions($create, $decl, new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public')), $builder, $sql);

        self::assertSame([['child', TableResolutionKind::Declared], ['users', TableResolutionKind::Missing]], array_map(static fn ($t): array => [$t->name->name, $t->resolution], $builder->tables));
        self::assertEqualsCanonicalizing(['id', 'owner'], array_map(static fn ($c): string => $c->name, $builder->columns));
        self::assertSame(['Relation "users" does not exist'], array_map(static fn ($d): string => $d->message, $builder->diagnostics));
    }
}
