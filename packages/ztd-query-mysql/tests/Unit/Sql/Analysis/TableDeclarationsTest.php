<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\ReferentialAction as DeclaredAction;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\Key\ReferentialAction;

#[CoversClass(TableDeclarations::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
final class TableDeclarationsTest extends TestCase
{
    public function testFromDefinitionDeclaresTheColumnsOfTheDefinition(): void
    {
        $definition = (new MySqlSchemaParser())->parse(
            "CREATE TABLE child (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(10) NOT NULL DEFAULT ('x'), "
            . "kind ENUM('a','b'), total INT AS (id * 2) STORED)",
        );
        self::assertNotNull($definition);

        $declaration = (new TableDeclarations())->fromDefinition('child', $definition);

        self::assertSame('child', $declaration->name->name);
        self::assertNull($declaration->name->schema);
        self::assertSame(RelationKind::BaseTable, $declaration->kind);
        self::assertTrue($declaration->complete);
        self::assertSame(['id'], $declaration->primaryKey);
        self::assertSame(
            [
                ['id', 'INT', TypeCategory::Integer, Nullability::NonNull, false, false, true, null, true, null, []],
                ['code', 'VARCHAR(10)', TypeCategory::Text, Nullability::NonNull, true, false, false, "'x'", false, null, []],
                ['kind', "ENUM('a','b')", TypeCategory::Text, Nullability::Nullable, false, false, false, null, false, null, ['a', 'b']],
                ['total', 'INT', TypeCategory::Integer, Nullability::Nullable, false, true, false, null, false, 'id * 2', []],
            ],
            array_map(static fn (ColumnDeclaration $column): array => [
                $column->name,
                $column->type->declaredType,
                $column->type->category,
                $column->nullability,
                $column->hasDefault,
                $column->generated,
                $column->primaryKey,
                $column->defaultExpression,
                $column->autoIncrement,
                $column->generatedExpression,
                $column->type->enumValues,
            ], $declaration->columns),
        );
    }

    public function testFromDefinitionDeclaresUniqueAndForeignKeys(): void
    {
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE child (id INT PRIMARY KEY, code INT, parent_id INT, UNIQUE (code), UNIQUE KEY named (code, parent_id), '
            . 'FOREIGN KEY (parent_id) REFERENCES parent (id) ON DELETE CASCADE, '
            . 'CONSTRAINT fk2 FOREIGN KEY (parent_id) REFERENCES other (pid) ON UPDATE SET NULL)',
        );
        self::assertNotNull($definition);

        $declaration = (new TableDeclarations())->fromDefinition('child', $definition);

        self::assertSame(
            [['code', ['code']], ['named', ['code', 'parent_id']]],
            array_map(static fn (UniqueConstraint $unique): array => [$unique->name, $unique->columns], $declaration->uniqueConstraints),
        );
        self::assertSame(
            [
                ['child_ibfk_1', ['parent_id'], 'parent', ['id'], DeclaredAction::Cascade, DeclaredAction::NoAction],
                ['fk2', ['parent_id'], 'other', ['pid'], DeclaredAction::NoAction, DeclaredAction::SetNull],
            ],
            array_map(static fn (ForeignKeyConstraint $key): array => [
                $key->name,
                $key->columns,
                $key->referencedTable->name,
                $key->referencedColumns,
                $key->onDelete,
                $key->onUpdate,
            ], $declaration->foreignKeys),
        );
    }

    #[TestWith([ReferentialAction::Cascade, DeclaredAction::Cascade])]
    #[TestWith([ReferentialAction::Restrict, DeclaredAction::Restrict])]
    #[TestWith([ReferentialAction::SetNull, DeclaredAction::SetNull])]
    #[TestWith([ReferentialAction::SetDefault, DeclaredAction::SetDefault])]
    #[TestWith([ReferentialAction::NoAction, DeclaredAction::NoAction])]
    public function testAction(ReferentialAction $action, DeclaredAction $expected): void
    {
        self::assertSame($expected, TableDeclarations::action($action));
    }

    public function testFromColumnsDeclaresAnIncompleteTableOfUnknownColumns(): void
    {
        $declaration = (new TableDeclarations())->fromColumns('orders', ['id', 'note']);

        self::assertSame('orders', $declaration->name->name);
        self::assertSame(RelationKind::BaseTable, $declaration->kind);
        self::assertFalse($declaration->complete);
        self::assertSame(
            [['id', TypeCategory::Unknown, Nullability::Nullable], ['note', TypeCategory::Unknown, Nullability::Nullable]],
            array_map(static fn (ColumnDeclaration $column): array => [$column->name, $column->type->category, $column->nullability], $declaration->columns),
        );
    }

    public function testFromViewFieldsDeclaresAViewOfTheNamedFields(): void
    {
        $declaration = (new TableDeclarations())->fromViewFields('v', [
            new Field('id', new Span(7, 9), new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull),
            new Field('n', new Span(11, 12), TypeHint::unknown(), Nullability::Nullable),
        ], true);

        self::assertSame('v', $declaration->name->name);
        self::assertSame(RelationKind::View, $declaration->kind);
        self::assertTrue($declaration->complete);
        self::assertSame(
            [['id', TypeCategory::Integer, Nullability::NonNull], ['n', TypeCategory::Unknown, Nullability::Nullable]],
            array_map(static fn (ColumnDeclaration $column): array => [$column->name, $column->type->category, $column->nullability], $declaration->columns),
        );
    }

    public function testFromViewFieldsLeavesOutUnnamedFieldsAndMarksTheViewIncomplete(): void
    {
        $declaration = (new TableDeclarations())->fromViewFields('v', [
            new Field(null, new Span(7, 8), TypeHint::unknown(), Nullability::Unknown),
            new Field('n', new Span(10, 11), TypeHint::unknown(), Nullability::Nullable),
        ], true);

        self::assertFalse($declaration->complete);
        self::assertSame(['n'], array_map(static fn (ColumnDeclaration $column): string => $column->name, $declaration->columns));
    }

    public function testFromViewFieldsKeepsAnIncompleteShapeIncomplete(): void
    {
        self::assertFalse((new TableDeclarations())->fromViewFields('v', [], false)->complete);
    }

    public function testTypeReadsEnumMembersWithBackslashEscapes(): void
    {
        self::assertSame(["a'b", 'c'], (new TableDeclarations())->type("ENUM('a\\'b','c')")->enumValues);
        self::assertSame(['a\\b'], (new TableDeclarations(true))->type("ENUM('a\\\\b')")->enumValues);
    }

    public function testTypeReadsEnumMembersWithoutBackslashEscapes(): void
    {
        self::assertSame(['a\\\\b'], (new TableDeclarations(false))->type("ENUM('a\\\\b')")->enumValues);
    }

    public function testTypeClassifiesTheDeclaredType(): void
    {
        $type = (new TableDeclarations())->type('BIGINT UNSIGNED');

        self::assertSame(TypeCategory::Integer, $type->category);
        self::assertTrue($type->unsigned);
    }

    public function testTypeOfNoDeclaredTypeIsUnknown(): void
    {
        self::assertSame(TypeCategory::Unknown, (new TableDeclarations())->type(null)->category);
    }

    public function testFromDefinitionKeepsTheCheckConstraintsAsTheyWereNamed(): void
    {
        $definition = new \ZtdQuery\Schema\TableDefinition(['qty'], ['qty' => 'INT'], [], [], [], checkConstraints: [new \ZtdQuery\Schema\CheckConstraint('t_chk_4', 'qty > 0', false)]);

        $declaration = (new TableDeclarations())->fromDefinition('t', $definition);

        self::assertSame('t_chk_4', $declaration->checkConstraints[0]->name ?? null);
        self::assertSame('qty > 0', $declaration->checkConstraints[0]->expression ?? null);
        self::assertFalse($declaration->checkConstraints[0]->enforced ?? true);
        self::assertNull($declaration->checkConstraints[0]->span ?? null);
    }
}
