<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function count;
use function implode;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

use function strtoupper;
use function trim;

/**
 * Extracts column defaults, generated expressions, and inline/table constraints from SQLite `CREATE TABLE` CST nodes.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class TableConstraintBinder
{
    /**
     * Extracts `[expression, span]` from a `DEFAULT` column constraint node.
     *
     * @return array{?string, ?Span}
     */
    public static function extractDefault(Node $ccons, string $sql): array
    {
        $expr = NameCodec::childNode($ccons, 'expr');
        if ($expr !== null) {
            $span = NameCodec::spanOf($expr);

            return [trim($span->slice($sql)), $span];
        }
        $elements = [];
        $seenDefault = false;
        foreach ($ccons->children as $child) {
            if ($child instanceof Token && $child->name === 'DEFAULT') {
                $seenDefault = true;
                continue;
            }
            if (!$seenDefault) {
                continue;
            }
            if ($child instanceof Node && $child->tokens() === []) {
                continue;
            }
            $elements[] = $child;
        }
        if ($elements === []) {
            return [null, null];
        }
        $span = NameCodec::coverSpan($elements);

        return [trim($span->slice($sql)), $span];
    }

    /**
     * Extracts `[expression, span, storage]` from a SQLite `generated` node (`AS (expr) [STORED|VIRTUAL]`).
     *
     * @return array{?string, ?Span, GeneratedStorage}
     */
    public static function extractGenerated(Node $generated, string $sql): array
    {
        $expr = NameCodec::childNode($generated, 'expr');
        $span = $expr !== null ? NameCodec::spanOf($expr) : null;
        $text = $span !== null ? trim($span->slice($sql)) : null;
        $storage = GeneratedStorage::Virtual;
        foreach ($generated->children as $child) {
            if ($child instanceof Token && strtoupper($child->text) === 'STORED') {
                $storage = GeneratedStorage::Stored;
            }
        }

        return [$text, $span, $storage];
    }

    /**
     * Extracts inline `UNIQUE`, `REFERENCES`, and `CHECK` constraints declared on a single column.
     *
     * @return array{unique: list<UniqueConstraint>, foreignKeys: list<ForeignKeyConstraint>, checks: list<CheckConstraint>}
     */
    public static function extractInlineConstraints(string $columnName, ?Node $cargList, string $sql): array
    {
        $unique = [];
        $foreignKeys = [];
        $checks = [];
        if ($cargList === null) {
            return ['unique' => $unique, 'foreignKeys' => $foreignKeys, 'checks' => $checks];
        }
        $pendingName = null;
        foreach ($cargList->find('ccons') as $ccons) {
            if (NameCodec::hasToken($ccons, 'CONSTRAINT')) {
                $nm = NameCodec::childNode($ccons, 'nm');
                $pendingName = $nm !== null ? NameCodec::extractName($nm) : null;
                continue;
            }
            $span = NameCodec::spanOf($ccons);
            if (NameCodec::hasToken($ccons, 'UNIQUE')) {
                $unique[] = new UniqueConstraint($pendingName, [$columnName], $span);
                $pendingName = null;
            } elseif (NameCodec::hasToken($ccons, 'REFERENCES')) {
                $fk = self::buildForeignKey([$columnName], $ccons, $pendingName, $span);
                if ($fk !== null) {
                    $foreignKeys[] = $fk;
                }
                $pendingName = null;
            } elseif (NameCodec::hasToken($ccons, 'CHECK')) {
                $expr = NameCodec::childNode($ccons, 'expr');
                if ($expr !== null) {
                    $exprSpan = NameCodec::spanOf($expr);
                    $checks[] = new CheckConstraint($pendingName, trim($exprSpan->slice($sql)), $exprSpan, $span, $columnName);
                }
                $pendingName = null;
            }
        }

        return ['unique' => $unique, 'foreignKeys' => $foreignKeys, 'checks' => $checks];
    }

    /**
     * Extracts table-level `PRIMARY KEY`, `UNIQUE`, `FOREIGN KEY`, and `CHECK` constraints from `conslist_opt`.
     *
     * @return array{primaryKey: list<string>, unique: list<UniqueConstraint>, foreignKeys: list<ForeignKeyConstraint>, checks: list<CheckConstraint>}
     */
    public static function extractTableConstraints(?Node $consListOpt, string $sql): array
    {
        $pk = [];
        $unique = [];
        $foreignKeys = [];
        $checks = [];
        if ($consListOpt === null) {
            return ['primaryKey' => $pk, 'unique' => $unique, 'foreignKeys' => $foreignKeys, 'checks' => $checks];
        }
        $pendingName = null;
        foreach ($consListOpt->find('tcons') as $tcons) {
            if (NameCodec::hasToken($tcons, 'CONSTRAINT')) {
                $nm = NameCodec::childNode($tcons, 'nm');
                $pendingName = $nm !== null ? NameCodec::extractName($nm) : null;
                continue;
            }
            $span = NameCodec::spanOf($tcons);
            if (NameCodec::hasToken($tcons, 'PRIMARY')) {
                $sort = NameCodec::childNode($tcons, 'sortlist');
                $pk = $sort !== null ? self::extractSortListNames($sort, $sql) : $pk;
            } elseif (NameCodec::hasToken($tcons, 'UNIQUE')) {
                $sort = NameCodec::childNode($tcons, 'sortlist');
                $cols = $sort !== null ? self::extractSortListNames($sort, $sql) : [];
                if ($cols !== []) {
                    $unique[] = new UniqueConstraint($pendingName, $cols, $span);
                }
            } elseif (NameCodec::hasToken($tcons, 'FOREIGN')) {
                $fk = self::buildForeignKey(self::extractEidNames(NameCodec::childNode($tcons, 'eidlist')), $tcons, $pendingName, $span);
                if ($fk !== null) {
                    $foreignKeys[] = $fk;
                }
            } elseif (NameCodec::hasToken($tcons, 'CHECK')) {
                $check = self::buildCheck($tcons, $pendingName, $span, $sql);
                if ($check !== null) {
                    $checks[] = $check;
                }
            }
            $pendingName = null;
        }

        return ['primaryKey' => $pk, 'unique' => $unique, 'foreignKeys' => $foreignKeys, 'checks' => $checks];
    }

    /**
     * Extracts column names from an `eidlist` node.
     *
     * @return list<string>
     */
    public static function extractEidNames(?Node $eidList): array
    {
        if ($eidList === null) {
            return [];
        }
        $cols = [];
        foreach (FromBinder::collectIdList($eidList) as $nm) {
            $cols[] = NameCodec::extractName($nm);
        }

        return $cols;
    }

    /**
     * Builds a `CheckConstraint` from a `ccons` or `tcons` node carrying `CHECK (expr)`.
     */
    public static function buildCheck(Node $node, ?string $name, Span $span, string $sql): ?CheckConstraint
    {
        $expr = NameCodec::childNode($node, 'expr');
        if ($expr === null) {
            return null;
        }
        $exprSpan = NameCodec::spanOf($expr);

        return new CheckConstraint($name, trim($exprSpan->slice($sql)), $exprSpan, $span);
    }

    /**
     * Builds a `ForeignKeyConstraint` from a `ccons` or `tcons` node carrying `REFERENCES`.
     *
     * @param list<string> $columns
     */
    public static function buildForeignKey(array $columns, Node $node, ?string $name, Span $span): ?ForeignKeyConstraint
    {
        $refNm = NameCodec::childNode($node, 'nm');
        if ($refNm === null) {
            return null;
        }
        $target = new QualifiedName(null, NameCodec::requiredName($refNm));
        $refCols = CteBinder::extractEidListNames(NameCodec::childNode($node, 'eidlist_opt'));
        [$onDelete, $onUpdate] = self::extractReferentialActions(NameCodec::childNode($node, 'refargs'));

        return new ForeignKeyConstraint($name, $columns, $target, $refCols, $onDelete, $onUpdate, $span);
    }

    /**
     * Extracts `[onDelete, onUpdate]` referential actions from a SQLite `refargs` node.
     *
     * @return array{?ReferentialAction, ?ReferentialAction}
     */
    public static function extractReferentialActions(?Node $refArgs): array
    {
        if ($refArgs === null) {
            return [null, null];
        }
        $onDelete = null;
        $onUpdate = null;
        foreach ($refArgs->find('refarg') as $refArg) {
            $refAct = NameCodec::childNode($refArg, 'refact');
            if ($refAct === null) {
                continue;
            }
            $action = self::mapReferentialAction($refAct);
            if ($action === null) {
                continue;
            }
            if (NameCodec::hasToken($refArg, 'DELETE')) {
                $onDelete = $action;
            } elseif (NameCodec::hasToken($refArg, 'UPDATE')) {
                $onUpdate = $action;
            }
        }

        return [$onDelete, $onUpdate];
    }

    /**
     * Maps a SQLite `refact` node to a `ReferentialAction` enum case.
     */
    public static function mapReferentialAction(Node $refAct): ?ReferentialAction
    {
        $parts = [];
        foreach ($refAct->tokens() as $tok) {
            $parts[] = strtoupper($tok->text);
        }

        return match (implode(' ', $parts)) {
            'CASCADE' => ReferentialAction::Cascade,
            'RESTRICT' => ReferentialAction::Restrict,
            'SET NULL' => ReferentialAction::SetNull,
            'SET DEFAULT' => ReferentialAction::SetDefault,
            'NO ACTION' => ReferentialAction::NoAction,
            default => null,
        };
    }

    /**
     * Extracts ordered column names (or raw key expressions) from a SQLite `sortlist` node.
     *
     * @return list<string>
     */
    public static function extractSortListNames(Node $sortList, string $sql): array
    {
        $cols = [];
        foreach (NameCodec::unroll($sortList, static fn (Node $level): ?Node => NameCodec::childNode($level, 'sortlist')) as $level) {
            $expr = NameCodec::childNode($level, 'expr');
            if ($expr === null) {
                continue;
            }
            $tokens = $expr->tokens();
            $cols[] = count($tokens) === 1
                ? NameCodec::unquote($tokens[0]->text)
                : trim(NameCodec::spanOf($expr)->slice($sql));
        }

        return $cols;
    }
}
