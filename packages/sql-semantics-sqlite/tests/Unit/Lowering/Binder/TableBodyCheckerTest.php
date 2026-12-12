<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableBodyChecker;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\QualifiedName;

#[CoversClass(TableBodyChecker::class)]
final class TableBodyCheckerTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function providerSecondPrimaryKeys(): array
    {
        return [
            'a column key and a table key' => ['CREATE TABLE t (a PRIMARY KEY, b, PRIMARY KEY (b))'],
            'two column keys' => ['CREATE TABLE t (a PRIMARY KEY, b PRIMARY KEY)'],
            'two table keys' => ['CREATE TABLE t (a, b, PRIMARY KEY (a), PRIMARY KEY (b))'],
        ];
    }

    public function testAssertOnePrimaryKeyAcceptsATableWithOnePrimaryKey(): void
    {
        $platform = Platform::shared();
        $parser = $platform->parser($platform->profile(null, null, ParameterStyle::Native));

        TableBodyChecker::assertOnePrimaryKey(new QualifiedName(null, 't'), $parser->parse('CREATE TABLE t (a PRIMARY KEY, b UNIQUE)')->find('create_table_args')[0]);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('providerSecondPrimaryKeys')]
    public function testAssertOnePrimaryKeyStopsAtASecondPrimaryKeyItCannotBind(string $sql): void
    {
        $platform = Platform::shared();
        $parser = $platform->parser($platform->profile(null, null, ParameterStyle::Native));

        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('Table "t" declares a second primary key');
        TableBodyChecker::assertOnePrimaryKey(new QualifiedName(null, 't'), $parser->parse($sql)->find('create_table_args')[0]);
    }

    public function testReportUnknownColumnsFlagsConstraintsOnUndeclaredColumns(): void
    {
        $statement = (new Semantics())->inspect('CREATE TABLE t (a, b, UNIQUE (A), UNIQUE (rowid), PRIMARY KEY (missing), FOREIGN KEY (gone) REFERENCES o (id))');

        self::assertSame(
            [DiagnosticCode::UnknownColumn, DiagnosticCode::UnknownColumn, DiagnosticCode::UnknownColumn],
            array_map(static fn ($diagnostic) => $diagnostic->code, $statement->diagnostics()),
        );
        self::assertSame("Constraint column 'missing' does not exist.", $statement->diagnostics()[0]->message);
    }
}
