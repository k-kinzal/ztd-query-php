<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite;

use function array_shift;
use function dirname;
use function hash_file;
use function in_array;

use InvalidArgumentException;
use SqlParser\Parser\SqlParser;
use SqlParser\Resource\VersionRegistry;
use SqlParser\Sqlite\SqliteParser;
use SqlSemantics\Contract\Mode;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisContext;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Productions;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\TableDeclaration;

use function str_starts_with;
use function strcasecmp;

/**
 * Wires the SQLite grammar releases, parser instances, and production tables into semantic analysis.
 *
 * @visibility SqlSemantics
 */
final class Platform
{
    private static ?self $shared = null;

    /**
     * @var array<string, SqlParser>
     */
    private array $parsers = [];

    /**
     * @var array<string, Productions>
     */
    private array $productionsCache = [];

    /**
     * Shares the parser and production-table cache within this database package.
     */
    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    /**
     * Fixes the profile of a shipped SQLite release; SQLite reads SQL under no session mode.
     *
     * @throws InvalidArgumentException When the release is not shipped, a mode is given, or grammar artifacts differ
     */
    public function profile(?string $version, ?Mode $mode, ParameterStyle $parameters): LanguageProfile
    {
        if ($mode !== null) {
            throw new InvalidArgumentException('SQLite reads SQL under no session mode; ' . $mode::class . ' given.');
        }
        $registry = new VersionRegistry();
        $name = $version ?? $registry->resolve('sqlite')->name;
        $release = GrammarRelease::tryFrom(str_starts_with($name, 'sqlite-') ? $name : 'sqlite-' . $name);
        if ($release === null || !in_array($release->value, $registry->names('sqlite'), true)) {
            throw new InvalidArgumentException('No semantic profile exists for the selected grammar release.');
        }
        $artifact = $registry->resolve('sqlite', $release->value);
        if (hash_file('sha256', $artifact->tablePath) !== $release->grammarDigest() || hash_file('sha256', $artifact->keywordPath) !== $release->keywordDigest()) {
            throw new InvalidArgumentException('The installed grammar artifacts do not match the fixed semantic profile.');
        }

        return new LanguageProfile($release, $parameters);
    }

    /**
     * Returns the parser for a profile, created once per grammar release.
     */
    public function parser(LanguageProfile $profile): SqlParser
    {
        $key = $profile->grammar->value;

        return $this->parsers[$key] ??= new SqliteParser($profile->grammar->value);
    }

    /**
     * Returns the production lookup table for the grammar release, cached per release.
     */
    public function productions(LanguageProfile $profile): Productions
    {
        $key = $profile->grammar->value;

        return $this->productionsCache[$key] ??= Productions::load(dirname(__DIR__) . '/resources/productions/' . $key . '.php');
    }

    /**
     * Creates an analysis context: SQLite searches `temp`, then `main`, then any attached schemas, case-insensitively.
     *
     * @param list<string>|null $searchPath
     * @param list<TableDeclaration> $tables
     * @throws InvalidArgumentException When the search path does not start with `main`
     */
    public function context(LanguageProfile $profile, ?array $searchPath, array $tables, bool $complete): AnalysisContext
    {
        $schemas = $searchPath ?? ['main'];
        if ($schemas !== [] && strcasecmp($schemas[0], 'temp') === 0) {
            array_shift($schemas);
        }
        if ($schemas === [] || strcasecmp($schemas[0], 'main') !== 0) {
            throw new InvalidArgumentException('SQLite searches temp, main, then the attached schemas.');
        }
        $path = ['temp', ...$schemas];
        $catalog = new Catalog($tables, $path, true, $complete, $schemas[0]);

        return new AnalysisContext($profile, $catalog);
    }
}
