<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Span;

#[CoversClass(TableConstraintBinder::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(Platform::class)]
final class TableConstraintBinderTest extends TestCase
{
    public function testExtractColumnConstraintsReadsDefaultAutoIncUniqueGeneratedAndFk(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $idNode = DdlBinder::findDescendant($parser->parse('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY)'), ['column_def']);
        self::assertNotNull($idNode);
        $idMeta = TableConstraintBinder::extractColumnConstraints($idNode, 'id');
        self::assertTrue($idMeta['autoIncrement']);
        self::assertTrue($idMeta['isPrimaryKey']);

        $emailNode = DdlBinder::findDescendant($parser->parse("CREATE TABLE t (email VARCHAR(255) UNIQUE DEFAULT 'a@b.c' CHECK (email <> ''))"), ['column_def']);
        self::assertNotNull($emailNode);
        $emailMeta = TableConstraintBinder::extractColumnConstraints($emailNode, 'email');
        self::assertTrue($emailMeta['isUnique']);
        self::assertSame("'a@b.c'", $emailMeta['defaultExpression']);
        self::assertCount(1, $emailMeta['inlineChecks']);
    }

    public function testExtractTableConstraintsReadsPkUniqueFkAndCheck(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $create = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE orders (id INT, user_id INT, code VARCHAR(10), total DECIMAL(10,2), PRIMARY KEY (id), CONSTRAINT uq_code UNIQUE (code), CONSTRAINT fk_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE RESTRICT, CONSTRAINT chk_total CHECK (total >= 0))'),
            ['create_table_stmt'],
        );
        self::assertNotNull($create);

        $constraints = TableConstraintBinder::extractTableConstraints($create);

        self::assertSame(['id'], $constraints['primaryKey']);
        self::assertCount(1, $constraints['uniqueConstraints']);
        self::assertSame('uq_code', $constraints['uniqueConstraints'][0]->name);
        self::assertCount(1, $constraints['foreignKeys']);
        self::assertSame('fk_user', $constraints['foreignKeys'][0]->name);
        self::assertSame(ReferentialAction::Cascade, $constraints['foreignKeys'][0]->onDelete);
        self::assertSame(ReferentialAction::Restrict, $constraints['foreignKeys'][0]->onUpdate);
        self::assertCount(1, $constraints['checkConstraints']);
        self::assertSame('chk_total', $constraints['checkConstraints'][0]->name);
    }

    public function testClassifyTableConstraintPopulatesMatchingBucket(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $constraint = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (a INT, b INT, UNIQUE KEY uq_ab (a, b))'),
            ['table_constraint_def'],
        );
        self::assertNotNull($constraint);

        $pk = [];
        $uniques = [];
        $fks = [];
        $checks = [];
        TableConstraintBinder::classifyTableConstraint($constraint, $pk, $uniques, $fks, $checks);

        self::assertSame([], $pk);
        self::assertCount(1, $uniques);
        self::assertSame(['a', 'b'], $uniques[0]->columns);
        self::assertSame('uq_ab', $uniques[0]->name);
    }

    public function testExtractIndexDeclarationReadsUniqueIndexColumns(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $stmt = DdlBinder::findDescendant(
            $parser->parse('CREATE UNIQUE INDEX idx_users_email ON users (email, id)'),
            ['create_index_stmt'],
        );
        self::assertNotNull($stmt);

        $index = TableConstraintBinder::extractIndexDeclaration($stmt, new QualifiedName(null, 'users'));

        self::assertNotNull($index);
        self::assertSame('idx_users_email', $index->name->name);
        self::assertTrue($index->unique);
        self::assertSame(['email', 'id'], $index->columns);
    }

    public function testExtractDefaultExpressionReadsLiteralAndParenthesizedExpr(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $attr = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (n INT DEFAULT (1 + 2))'),
            ['column_attribute'],
        );
        self::assertNotNull($attr);

        [$expr, $span] = TableConstraintBinder::extractDefaultExpression($attr);

        self::assertSame('1 + 2', $expr);
        self::assertNotNull($span);
    }

    public function testExtractGeneratedInfoReadsStoredAndVirtualColumns(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $stored = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (a INT, b INT GENERATED ALWAYS AS (a * 2) STORED)'),
            ['column_def'],
        );
        self::assertNotNull($stored);
        $allCols = DdlBinder::findAllDescendants(
            $parser->parse('CREATE TABLE t (a INT, b INT GENERATED ALWAYS AS (a * 2) STORED)'),
            ['column_def'],
        );

        [$storage, $expr, $span] = TableConstraintBinder::extractGeneratedInfo($allCols[1]);

        self::assertSame(GeneratedStorage::Stored, $storage);
        self::assertSame('a * 2', $expr);
        self::assertNotNull($span);
    }

    public function testParseForeignKeyReadsTargetTableColumnsAndActions(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $ref = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE o (uid INT, FOREIGN KEY (uid) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE)'),
            ['references'],
        );
        self::assertNotNull($ref);

        $fk = TableConstraintBinder::parseForeignKey($ref, ['uid'], 'fk_o_u', new Span(0, 50));

        self::assertNotNull($fk);
        self::assertSame('users', $fk->referencedTable->name);
        self::assertSame(['id'], $fk->referencedColumns);
        self::assertSame(ReferentialAction::SetNull, $fk->onDelete);
        self::assertSame(ReferentialAction::Cascade, $fk->onUpdate);
    }

    public function testExtractReferentialActionsReadsOnDeleteAndOnUpdate(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $ref = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE o (uid INT, FOREIGN KEY (uid) REFERENCES users(id) ON DELETE CASCADE ON UPDATE NO ACTION)'),
            ['references'],
        );
        self::assertNotNull($ref);

        [$onDelete, $onUpdate] = TableConstraintBinder::extractReferentialActions($ref);

        self::assertSame(ReferentialAction::Cascade, $onDelete);
        self::assertSame(ReferentialAction::NoAction, $onUpdate);
    }

    public function testMapReferentialActionMapsAllSqlActions(): void
    {
        self::assertSame(ReferentialAction::Cascade, TableConstraintBinder::mapReferentialAction('CASCADE'));
        self::assertSame(ReferentialAction::SetNull, TableConstraintBinder::mapReferentialAction('SET   NULL'));
        self::assertSame(ReferentialAction::SetDefault, TableConstraintBinder::mapReferentialAction('SET DEFAULT'));
        self::assertSame(ReferentialAction::Restrict, TableConstraintBinder::mapReferentialAction('RESTRICT'));
        self::assertSame(ReferentialAction::NoAction, TableConstraintBinder::mapReferentialAction('NO ACTION'));
        self::assertNull(TableConstraintBinder::mapReferentialAction('OTHER'));
    }

    public function testParseCheckConstraintExtractsExpressionAndName(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $chkNode = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (age INT, CONSTRAINT chk_age CHECK (age >= 18))'),
            ['check_constraint'],
        );
        self::assertNotNull($chkNode);

        $chk = TableConstraintBinder::parseCheckConstraint($chkNode, 'chk_age', new Span(0, 30));

        self::assertNotNull($chk);
        self::assertSame('chk_age', $chk->name);
        self::assertSame('age >= 18', $chk->expression);
    }

    public function testExtractColumnConstraintsReadsWhetherAnInlineCheckIsEnforced(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $node = DdlBinder::findDescendant($parser->parse('CREATE TABLE t (qty INT CHECK (qty > 0) NOT ENFORCED CHECK (qty < 9))'), ['column_def']);
        self::assertNotNull($node);

        $checks = TableConstraintBinder::extractColumnConstraints($node, 'qty')['inlineChecks'];

        self::assertSame([false, true], array_map(static fn ($check): bool => $check->enforced, $checks));
    }

    public function testExtractTableConstraintsReadsWhetherACheckIsEnforced(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $create = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (qty INT, CONSTRAINT a CHECK (qty > 0) NOT ENFORCED, CONSTRAINT b CHECK (qty < 9) ENFORCED, CHECK (qty <> 5) /*!80016 NOT ENFORCED */)'),
            ['create_table_stmt'],
        );
        self::assertNotNull($create);

        $checks = TableConstraintBinder::extractTableConstraints($create)['checkConstraints'];

        self::assertSame([false, true, false], array_map(static fn ($check): bool => $check->enforced, $checks));
    }

    public function testWithEnforcementReadsNotEnforced(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $tree = $parser->parse('CREATE TABLE t (qty INT, CHECK (qty > 0) NOT ENFORCED)');
        $enforcement = DdlBinder::findDescendant($tree, ['constraint_enforcement']);
        self::assertNotNull($enforcement);

        $check = TableConstraintBinder::withEnforcement(new CheckConstraint(null, 'qty > 0', new Span(0, 7)), $enforcement);

        self::assertFalse($check->enforced);
        self::assertSame('qty > 0', $check->expression);
    }

    public function testExtractKeyColumnNamesPreservesColumnOrder(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $constraint = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (a INT, b INT, PRIMARY KEY (b, a))'),
            ['table_constraint_def'],
        );
        self::assertNotNull($constraint);

        self::assertSame(['b', 'a'], TableConstraintBinder::extractKeyColumnNames($constraint));
    }

    public function testExtractConstraintNameReadsNamedConstraint(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $constraint = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (a INT, CONSTRAINT chk_a CHECK (a > 0))'),
            ['table_constraint_def'],
        );
        self::assertNotNull($constraint);

        self::assertSame('chk_a', TableConstraintBinder::extractConstraintName($constraint));
    }

    public function testExtractIndexAliasNameReadsUniqueKeyName(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $constraint = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (a INT, UNIQUE KEY idx_a (a))'),
            ['table_constraint_def'],
        );
        self::assertNotNull($constraint);

        self::assertSame('idx_a', TableConstraintBinder::extractIndexAliasName($constraint));
    }
}
