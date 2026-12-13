# Verifying Deriver's PHP manual inventory

The catalog measures which PHP syntax and function entries have linked specifications. An entry can appear in the manual before the corresponding PHP release ships. For example, this inventory includes `clamp()` without a linked specification. Choose the version of PHP to analyze in [your configuration](../../docs/configuration.md).

## Check the inventory

Use a source checkout of the monorepo. From `packages/deriver`, install the locked requirements tool once. The checks below then use the five local HTML excerpts and can run offline.

```sh
composer install --working-dir=../requirements
php ../requirements/bin/requirements check
php ../requirements/bin/requirements coverage --snapshot requirements-snapshot.json
```

Each definition, such as [the function index](../function.yaml), pins its excerpt by SHA-256 and keeps the official page URL. The coverage snapshot identifies units by URL, format and DOM location. Its fingerprints also cover the selected text and the specifications that claim it. Empty elements preserve positions occupied by omitted material, such as methods interleaved with functions. This lets you compare the excerpts directly with the original 3,876-unit inventory.

Use `check --live` to inspect quotations against today's pages explicitly. A live inventory may move or split across documents. For example, PHP now publishes a [separate manual for third-party extensions](https://www.php.net/manual/extensions/).

## Reproduce the excerpts

These excerpts use the English manual and rendering tools from the October 2026 inventory. The extractor reads the static HTML from PhD's PHP output, preserves the layout positions from [the site header](https://github.com/php/web-php/blob/bd45cf8c93fdee0414be29787415d3ba804b486e/include/header.inc#L324-L374) and [manual header](https://github.com/php/web-php/blob/bd45cf8c93fdee0414be29787415d3ba804b486e/include/shared-manual.inc#L337), and compares every selected location and text before writing the files. It never reads the expected coverage snapshot.

Run these commands from `packages/deriver` with Git, PHP CLI, DOM, XMLReader, SQLite3 and the requirements dependencies installed. Fetching the three pinned upstream revisions requires network access. The build takes place in a fresh temporary directory. Each `cmp` exits silently when its excerpt matches the committed file.

```sh
set -eu
manual="$(mktemp -d)"
(
    cd "$manual"
    fetch_php_sources() {
        git init -q "$1"
        git -C "$1" fetch -q --no-tags --depth=1 "https://github.com/php/$2.git" "$3"
        git -C "$1" checkout -q --detach "$3"
    }
    fetch_php_sources en doc-en aa135ef2689157299c23fd4b8eb8c4f70733deaa
    fetch_php_sources doc-base doc-base a99f4372a97499886afc5ddde0f75cdfdd138e4a
    fetch_php_sources phd phd d927213d2e417899163ba830404805d2134e42cb
    php -d memory_limit=2G doc-base/configure.php --quiet
    php -d memory_limit=2G phd/render.php -d doc-base/.manual.xml -P PHP -f php \
        -p indexes.functions -p reserved.constants -p langref=false \
        -p reserved.keywords -p language.operators.precedence
    mkdir excerpts
)
php requirements/manual/extract.php "$manual/output/php-web" "$manual/excerpts"
for page in requirements/manual/*.html; do
    cmp "$page" "$manual/excerpts/$(basename "$page")"
done
```

For a deliberate update, review the source revisions, extracted text, omitted entries and new entries before changing the digests. Run `check`, compare coverage with the previous snapshot and verify the linked tests with `spec --strict`. Keep the inventory unchanged when only the site's presentation changes.

## Attribution

The excerpts adapt the [PHP Manual](https://www.php.net/manual/en/) by the PHP Documentation Group under the [Creative Commons Attribution 3.0 license or later](https://www.php.net/manual/en/copyright.php). Each excerpt names its source page. Deriver retains the selected labels, links and structural context, normalizes whitespace and omits unrelated text, navigation and examples.
