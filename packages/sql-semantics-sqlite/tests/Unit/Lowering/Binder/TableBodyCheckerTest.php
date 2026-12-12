<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableBodyChecker;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\TypeHint;

#[CoversClass(TableBodyChecker::class)]
final class TableBodyCheckerTest extends TestCase
{
    public function testAssertOnePrimaryKeyRejectsASecondPrimaryKey(): void
    {
        $platform = Platform::shared();
        $parser = $platform->parser($platform->profile(null, null, ParameterStyle::Native));
        TableBodyChecker::assertOnePrimaryKey(new QualifiedName(null, 't'), $parser->parse('CREATE TABLE t (a PRIMARY KEY, b UNIQUE)')->find('create_table_args')[0]);

        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('table "t" has more than one primary key');
        TableBodyChecker::assertOnePrimaryKey(new QualifiedName(null, 't'), $parser->parse('CREATE TABLE t (a PRIMARY KEY, b, PRIMARY KEY (b))')->find('create_table_args')[0]);
    }

    public function testAssertStoredColumnRejectsATableOfGeneratedColumns(): void
    {
        TableBodyChecker::assertStoredColumn([]);
        TableBodyChecker::assertStoredColumn([new ColumnDeclaration('a', TypeHint::unknown()), new ColumnDeclaration('b', TypeHint::unknown(), generated: true)]);

        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('must have at least one non-generated column');
        TableBodyChecker::assertStoredColumn([new ColumnDeclaration('b', TypeHint::unknown(), generated: true)]);
    }

    public function testReportUnknownColumnsFlagsConstraintsOnUndeclaredColumns(): void
    {
        $statement = (new Semantics())->inspect('CREATE TABLE t (a, b, UNIQUE (A), UNIQUE (rowid), PRIMARY KEY (missing), FOREIGN KEY (gone) REFERENCES o (id))');

        self::assertSame(
            [DiagnosticCode::UnknownColumn, DiagnosticCode::UnknownColumn, DiagnosticCode::UnknownColumn],
            array_map(static fn ($diagnostic) => $diagnostic->code, $statement->diagnostics()),
        );
    }
}
