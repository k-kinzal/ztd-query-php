<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Span;

#[CoversClass(TableConstraintBinder::class)]
#[UsesClass(\SqlSemantics\Platform\PostgreSql\Lowering\ConstraintTiming::class)]
#[UsesClass(NameCodec::class)]
final class TableConstraintBinderTest extends TestCase
{
    public function testExtractTableConstraintsParsesPkUniqueFkAndCheck(): void
    {
        $sql = 'CREATE TABLE orders (id INT, user_id INT, code TEXT, total NUMERIC(10, 2), CONSTRAINT pk_orders PRIMARY KEY (id), CONSTRAINT uq_code UNIQUE (code), CONSTRAINT fk_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE ON UPDATE RESTRICT, CONSTRAINT chk_total CHECK (total >= 0))';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $result = TableConstraintBinder::extractTableConstraints($tree->find('CreateStmt')[0], $sql);

        self::assertSame(['id'], $result['primaryKey']);
        self::assertCount(1, $result['uniques']);
        self::assertSame('uq_code', $result['uniques'][0]->name);
        self::assertSame(['code'], $result['uniques'][0]->columns);
        self::assertCount(1, $result['foreignKeys']);
        self::assertSame('fk_user', $result['foreignKeys'][0]->name);
        self::assertSame('users', $result['foreignKeys'][0]->referencedTable->name);
        self::assertSame(['id'], $result['foreignKeys'][0]->referencedColumns);
        self::assertSame(ReferentialAction::Cascade, $result['foreignKeys'][0]->onDelete);
        self::assertSame(ReferentialAction::Restrict, $result['foreignKeys'][0]->onUpdate);
        self::assertCount(1, $result['checks']);
        self::assertSame('chk_total', $result['checks'][0]->name);
        self::assertSame('total >= 0', $result['checks'][0]->expression);
    }

    /**
     * @return iterable<string, array{string, array{bool, bool}}>
     */
    public static function providerTimings(): iterable
    {
        yield 'column DEFERRABLE INITIALLY DEFERRED' => ['CREATE TABLE i (o INT REFERENCES p(id) DEFERRABLE INITIALLY DEFERRED)', [true, true]];
        yield 'column INITIALLY DEFERRED implies DEFERRABLE' => ['CREATE TABLE i (o INT REFERENCES p(id) INITIALLY DEFERRED)', [true, true]];
        yield 'column DEFERRABLE alone' => ['CREATE TABLE i (o INT REFERENCES p(id) DEFERRABLE)', [true, false]];
        yield 'column DEFERRABLE INITIALLY IMMEDIATE' => ['CREATE TABLE i (o INT REFERENCES p(id) DEFERRABLE INITIALLY IMMEDIATE)', [true, false]];
        yield 'column attributes after another constraint' => ['CREATE TABLE i (o INT REFERENCES p(id) NOT NULL)', [false, false]];
        yield 'table DEFERRABLE INITIALLY DEFERRED' => ['CREATE TABLE i (o INT, FOREIGN KEY (o) REFERENCES p(id) DEFERRABLE INITIALLY DEFERRED)', [true, true]];
        yield 'table INITIALLY DEFERRED implies DEFERRABLE' => ['CREATE TABLE i (o INT, CONSTRAINT x FOREIGN KEY (o) REFERENCES p(id) INITIALLY DEFERRED)', [true, true]];
        yield 'table NOT DEFERRABLE' => ['CREATE TABLE i (o INT, FOREIGN KEY (o) REFERENCES p(id) NOT DEFERRABLE INITIALLY IMMEDIATE)', [false, false]];
    }

    /**
     * @param array{bool, bool} $expected
     */
    #[DataProvider('providerTimings')]
    public function testExtractTableAndColumnConstraintsReadTheTimingAForeignKeyIsDeclaredWith(string $sql, array $expected): void
    {
        $create = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('CreateStmt')[0];
        $key = [...TableConstraintBinder::extractTableConstraints($create, $sql)['foreignKeys'], ...TableConstraintBinder::extractColumnConstraints($create->find('columnDef')[0], 'o', $sql)['foreignKeys']][0];

        self::assertSame($expected, [$key->deferrable, $key->initiallyDeferred]);
    }

    public function testExtractColumnConstraintsParsesInlineMetadata(): void
    {
        $sql = "CREATE TABLE items (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, sku TEXT NOT NULL UNIQUE DEFAULT 'n/a', owner_id INT REFERENCES users(id) ON DELETE SET NULL, price NUMERIC(8, 2) CHECK (price > 0), double_price NUMERIC(8, 2) GENERATED ALWAYS AS (price * 2) STORED)";
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $colDefs = $tree->find('columnDef');

        $idState = TableConstraintBinder::extractColumnConstraints($colDefs[0], 'id', $sql);
        self::assertTrue($idState['primaryKey']);
        self::assertTrue($idState['autoIncrement']);
        self::assertTrue($idState['notNull']);

        $skuState = TableConstraintBinder::extractColumnConstraints($colDefs[1], 'sku', $sql);
        self::assertTrue($skuState['unique']);
        self::assertTrue($skuState['hasDefault']);
        self::assertSame("'n/a'", $skuState['defaultExpression']);
        self::assertCount(1, $skuState['uniques']);

        $ownerState = TableConstraintBinder::extractColumnConstraints($colDefs[2], 'owner_id', $sql);
        self::assertCount(1, $ownerState['foreignKeys']);
        self::assertSame(ReferentialAction::SetNull, $ownerState['foreignKeys'][0]->onDelete);

        $priceState = TableConstraintBinder::extractColumnConstraints($colDefs[3], 'price', $sql);
        self::assertCount(1, $priceState['checks']);
        self::assertSame('price > 0', $priceState['checks'][0]->expression);

        $genState = TableConstraintBinder::extractColumnConstraints($colDefs[4], 'double_price', $sql);
        self::assertTrue($genState['generated']);
        self::assertSame('price * 2', $genState['generatedExpression']);
        self::assertSame(GeneratedStorage::Stored, $genState['generatedStorage']);
    }

    public function testApplyColumnConstraintUpdatesState(): void
    {
        $sql = 'CREATE TABLE t (a INT NOT NULL)';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $elem = $tree->find('ColConstraintElem')[0];
        $initial = [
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
        $updated = TableConstraintBinder::applyColumnConstraint($initial, $elem, 'a', null, NameCodec::spanOf($elem), $sql);

        self::assertTrue($updated['notNull']);
    }

    public function testApplyGeneratedHandlesIdentityAndStored(): void
    {
        $sql = 'CREATE TABLE t (id INT GENERATED BY DEFAULT AS IDENTITY, c INT GENERATED ALWAYS AS (id + 1) STORED)';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $elems = $tree->find('ColConstraintElem');
        $base = [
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
        $idState = TableConstraintBinder::applyGenerated($base, $elems[0], $sql);
        $storedState = TableConstraintBinder::applyGenerated($base, $elems[1], $sql);

        self::assertTrue($idState['autoIncrement']);
        self::assertTrue($idState['hasDefault']);
        self::assertSame('id + 1', $storedState['generatedExpression']);
        self::assertSame(GeneratedStorage::Stored, $storedState['generatedStorage']);
    }

    public function testExtractDefaultReturnsExpressionAndSpan(): void
    {
        $sql = 'CREATE TABLE t (n INT DEFAULT 42)';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        [$expr, $span] = TableConstraintBinder::extractDefault($tree->find('ColConstraintElem')[0], $sql);

        self::assertSame('42', $expr);
        self::assertNotNull($span);
        self::assertSame('42', $span->slice($sql));
    }

    public function testExtractForeignKeyExtractsReferencedTableAndActions(): void
    {
        $sql = 'CREATE TABLE c (pid INT, FOREIGN KEY (pid) REFERENCES p (id) ON DELETE SET DEFAULT ON UPDATE NO ACTION)';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $elem = $tree->find('ConstraintElem')[0];
        $fk = TableConstraintBinder::extractForeignKey($elem, null, ['pid'], NameCodec::spanOf($elem));

        self::assertNotNull($fk);
        self::assertSame('p', $fk->referencedTable->name);
        self::assertSame(['id'], $fk->referencedColumns);
        self::assertSame(ReferentialAction::SetDefault, $fk->onDelete);
        self::assertSame(ReferentialAction::NoAction, $fk->onUpdate);
    }

    public function testExtractCheckExtractsExpression(): void
    {
        $sql = 'CREATE TABLE t (n INT CHECK (n > 0))';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $elem = $tree->find('ColConstraintElem')[0];
        $check = TableConstraintBinder::extractCheck($elem, 'chk_n', NameCodec::spanOf($elem), $sql);

        self::assertNotNull($check);
        self::assertSame('chk_n', $check->name);
        self::assertSame('n > 0', $check->expression);
    }

    public function testExtractReferentialActionMapsAllActions(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');

        self::assertSame(ReferentialAction::Cascade, TableConstraintBinder::extractReferentialAction($parser->parse('CREATE TABLE c (p INT REFERENCES t(id) ON DELETE CASCADE)')->find('key_action')[0]));
        self::assertSame(ReferentialAction::Restrict, TableConstraintBinder::extractReferentialAction($parser->parse('CREATE TABLE c (p INT REFERENCES t(id) ON DELETE RESTRICT)')->find('key_action')[0]));
        self::assertSame(ReferentialAction::SetNull, TableConstraintBinder::extractReferentialAction($parser->parse('CREATE TABLE c (p INT REFERENCES t(id) ON DELETE SET NULL)')->find('key_action')[0]));
        self::assertSame(ReferentialAction::SetDefault, TableConstraintBinder::extractReferentialAction($parser->parse('CREATE TABLE c (p INT REFERENCES t(id) ON DELETE SET DEFAULT)')->find('key_action')[0]));
        self::assertSame(ReferentialAction::NoAction, TableConstraintBinder::extractReferentialAction($parser->parse('CREATE TABLE c (p INT REFERENCES t(id) ON DELETE NO ACTION)')->find('key_action')[0]));
        self::assertNull(TableConstraintBinder::extractReferentialAction(null));
    }

    public function testExtractColumnListExtractsOrderedColumnNames(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('CREATE TABLE t (a INT, b INT, PRIMARY KEY (a, b))');

        self::assertSame(['a', 'b'], TableConstraintBinder::extractColumnList($tree->find('columnList')[0]));
        self::assertSame([], TableConstraintBinder::extractColumnList(null));
    }

    public function testExtractIndexExtractsUniqueColumnsAndPartialWhere(): void
    {
        $sql = 'CREATE UNIQUE INDEX idx_active_email ON users (email, tenant_id) WHERE deleted_at IS NULL';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $idx = TableConstraintBinder::extractIndex($tree->find('IndexStmt')[0], new QualifiedName('public', 'users'), $sql);

        self::assertNotNull($idx);
        self::assertSame('idx_active_email', $idx->name->name);
        self::assertTrue($idx->unique);
        self::assertSame(['email', 'tenant_id'], $idx->columns);
        self::assertSame('deleted_at IS NULL', $idx->whereExpression);
        self::assertNotNull($idx->whereSpan);
        self::assertSame('deleted_at IS NULL', $idx->whereSpan->slice($sql));
    }

    public function testExtractIndexLeavesAnIndexWithoutANameUndeclared(): void
    {
        $sql = 'CREATE INDEX ON users USING btree (email)';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);

        self::assertNull(TableConstraintBinder::extractIndex($tree->find('IndexStmt')[0], new QualifiedName('public', 'users'), $sql));
    }

    public function testSliceSqlUsesSqlWhenPresentAndFallsBackToNode(): void
    {
        $sql = 'SELECT 1 + 2';
        $node = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('a_expr')[0];
        $span = NameCodec::spanOf($node);

        self::assertSame('1 + 2', TableConstraintBinder::sliceSql($sql, $node, $span));
        self::assertSame('1 + 2', TableConstraintBinder::sliceSql('', $node, new Span(0, 0)));
    }
}
