<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql;

use function dirname;
use function hash_file;
use function in_array;

use InvalidArgumentException;
use SqlParser\Lexer\ParameterSyntax;
use SqlParser\Parser\SqlParser;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlParser\PostgreSql\PostgreSqlVersion;
use SqlParser\Resource\VersionRegistry;
use SqlSemantics\Contract\Mode;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Lowering\Productions;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\TableDeclaration;

use function str_starts_with;

/**
 * Wires the PostgreSQL grammar releases, parser instances, and production tables into semantic analysis.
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
     * Fixes the profile of a shipped PostgreSQL release; PostgreSQL reads SQL under no session mode.
     *
     * @throws InvalidArgumentException When the release is not shipped, a mode is given, or grammar artifacts differ
     */
    public function profile(?string $version, ?Mode $mode, ParameterStyle $parameters): LanguageProfile
    {
        if ($mode !== null) {
            throw new InvalidArgumentException('PostgreSQL reads SQL under no session mode; ' . $mode::class . ' given.');
        }
        $registry = new VersionRegistry();
        $name = $version ?? $registry->resolve(PostgreSqlVersion::DIALECT)->name;
        $release = GrammarRelease::tryFrom(str_starts_with($name, 'pg-') ? $name : 'pg-' . $name);
        if ($release === null || !in_array($release->value, $registry->names(PostgreSqlVersion::DIALECT), true)) {
            throw new InvalidArgumentException('No semantic profile exists for the selected grammar release.');
        }
        $artifact = $registry->resolve(PostgreSqlVersion::DIALECT, $release->value);
        if (hash_file('sha256', $artifact->tablePath) !== $release->grammarDigest() || hash_file('sha256', $artifact->keywordPath) !== $release->keywordDigest()) {
            throw new InvalidArgumentException('The installed grammar artifacts do not match the fixed semantic profile.');
        }

        return new LanguageProfile($release, $parameters);
    }

    /**
     * Returns the parser for a profile, created once per grammar release and parameter style.
     */
    public function parser(LanguageProfile $profile): SqlParser
    {
        $key = $profile->grammar->value . ':' . $profile->parameters->value;
        $syntax = match ($profile->parameters) {
            ParameterStyle::Native => ParameterSyntax::Native,
            ParameterStyle::Named => ParameterSyntax::Named,
        };

        return $this->parsers[$key] ??= new PostgreSqlParser($profile->grammar->value, parameters: $syntax);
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
     * Creates an analysis context: PostgreSQL searches `pg_temp`, then the configured search path (`public` by default), case-sensitively after unquoted folding.
     *
     * @param list<string>|null $searchPath
     * @param list<TableDeclaration> $tables
     * @throws InvalidArgumentException When the search path is empty
     */
    public function context(LanguageProfile $profile, ?array $searchPath, array $tables, bool $complete): AnalysisContext
    {
        $schemas = $searchPath ?? ['public'];
        if ($schemas === []) {
            throw new InvalidArgumentException('PostgreSQL search path must contain at least one schema.');
        }
        $path = $schemas[0] === 'pg_temp' ? $schemas : ['pg_temp', ...$schemas];
        $defaultSchema = $schemas[0] === 'pg_temp' ? ($schemas[1] ?? 'public') : $schemas[0];
        $catalog = new Catalog($tables, $path, false, $complete, $defaultSchema);

        return new AnalysisContext($profile, $catalog);
    }
}
