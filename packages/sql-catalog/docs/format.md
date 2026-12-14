# Reports

| Reporter | Writes | Use |
|----------|--------|-----|
| `text` | `catalog.txt` | Reading in a terminal. The default on standard output. |
| `json` | `catalog.json`, `catalog-schema.json` | Committing and diffing. The default with `--output`. |
| `html` | `index.html` and the pages it links to | Browsing and sharing. |

Select one with `--reporter`. `json` and `html` write several files, so give them `--output`; on standard output they print only their main file.

## Text

One block per statement, followed by a summary:

```
src/Search.php:17  SELECT  742968908c6b
  in App\Search::run via pdo.query
  SELECT id FROM users WHERE name = '{$}'
  external-input
  [MEDIUM] dynamic-sql 1 value(s) are spliced into the statement text rather than bound.
  [HIGH] external-input A value from external input reaches the statement text.
```

The lines are the call site with the statement kind and ID, the enclosing function and the sink, the SQL, the [resolution](analysis.md#resolution), the bound values, the value candidates, and the [findings](analysis.md#findings).

The bound values (`:status = 'banned'|'active'`) are every value a placeholder can take. The value candidates are the values sent together in one execution, one `values:` line per way of executing the statement that was found, written as a tuple with one entry per placeholder in order:

```
src/UserRepository.php:20  SELECT  f9d7dd229bd1
  in App\UserRepository::findByStatus via pdo.prepare
  SELECT id FROM users WHERE team_id = :team AND status = :status
  resolved
  :team = int $teamId
  :status = 'banned'|'active'
  values: (int $teamId, 'banned')
  values: (int $teamId, 'active')
```

In a value, a literal is written as PHP writes it, and a value that was not pinned down is written as its type and the PHP expression it is read from, such as `int $teamId`. `∅` means nothing is bound to that placeholder. A tuple ending in `…` and marked `[partly known]` comes from an array of values that was only partly known, so more values may be sent; `[N more beyond the placeholders]` means the execution sends more values than the statement has placeholders.

## JSON

`catalog.json` is validated by `catalog-schema.json`, which is written next to it and also ships in the package as `resources/catalog-schema.json`. The document contains no timestamps, absolute paths or line-based identifiers, so the same source always produces the same bytes.

```json
{
    "$schema": "catalog-schema.json",
    "version": 3,
    "analysis": {
        "conditions": "fixed-only",
        "reachability": "not-assessed"
    },
    "summary": {
        "statements": 1,
        "resolved": 1,
        "undetermined": 0,
        "findings": 0
    },
    "statements": [
        {
            "id": "f9d7dd229bd1",
            "kind": "select",
            "sql": "SELECT id FROM users WHERE team_id = :team AND status = :status",
            "exact": true,
            "resolution": "resolved",
            "searchClosed": true,
            "correlated": true,
            "tables": ["users"],
            "site": {
                "file": "src/UserRepository.php",
                "line": 20,
                "function": "App\\UserRepository::findByStatus",
                "sink": "pdo.prepare"
            },
            "through": [],
            "placeholders": [
                {
                    "token": ":team",
                    "position": 0,
                    "name": "team",
                    "value": {"type": "int", "values": [], "exhaustive": false, "origins": ["parameter"], "expressions": ["$teamId"]}
                },
                {
                    "token": ":status",
                    "position": 1,
                    "name": "status",
                    "value": {"type": "string", "values": ["banned", "active"], "exhaustive": true, "origins": [], "expressions": []}
                }
            ],
            "parameterSets": [
                {
                    "values": [
                        {"type": "int", "values": [], "exhaustive": false, "origins": ["parameter"], "expressions": ["$teamId"]},
                        {"type": "string", "values": ["banned"], "exhaustive": true, "origins": [], "expressions": []}
                    ],
                    "complete": true,
                    "extra": 0
                },
                {
                    "values": [
                        {"type": "int", "values": [], "exhaustive": false, "origins": ["parameter"], "expressions": ["$teamId"]},
                        {"type": "string", "values": ["active"], "exhaustive": true, "origins": [], "expressions": []}
                    ],
                    "complete": true,
                    "extra": 0
                }
            ],
            "findings": []
        }
    ],
    "problems": []
}
```

| Field | Description |
|-------|-------------|
| `version` | The format version, `3`. Do not read a version you do not know. |
| `analysis` | Always `conditions: fixed-only` and `reachability: not-assessed`: only conditions the source fixes, such as a constant `true` or `false`, drop a branch; every other condition keeps both branches, and whether a statement can run at all is not assessed. See [analysis](analysis.md#statements). |
| `summary` | Counts of statements, of statements without gaps (`resolved`) and with gaps (`undetermined`), and of findings. |
| `statements[].id` | A stable identifier: a hash of the file, the enclosing function, the sink and the statement shape. It does not change when unrelated lines move. |
| `statements[].kind` | `select`, `insert`, `update`, `delete`, `replace`, `merge`, `truncate`, `create`, `alter`, `drop`, `call`, `show`, `explain`, `transaction`, `other` or `unknown`. |
| `statements[].sql` | The SQL text, with `{$}` for each unknown value. |
| `statements[].exact`, `resolution`, `searchClosed`, `correlated` | How complete the statement is. See [resolution](analysis.md#resolution). |
| `statements[].tables` | The tables named, in order and without repeats. A partly known name contains `{$}`; an unknown name is left out. |
| `statements[].site` | The `file` relative to the root, the `line`, the enclosing `function` (`Class::method`, a function name, or `{main}`), and the `sink` ID. |
| `statements[].through` | The functions followed to reach this reading, from the body the search started in to the one holding the call. |
| `statements[].placeholders[]` | Each placeholder in order: its `token` (such as `?`, `:id`, `$1` or `%s`), zero-based `position`, `name` for named placeholders, and bound `value`: every value it can take across all executions, or `null` when no binding was found. |
| `statements[].parameterSets[]` | The value candidates: the values one execution sends together, one set per way of executing the statement that was found. Empty when no values were found to be sent. |
| `…parameterSets[].values[]` | One value per placeholder, in the order of `placeholders`, or `null` when nothing is bound to that placeholder. |
| `…parameterSets[].complete` | `false` when the array of values was only partly known, so more values may be sent than are listed. |
| `…parameterSets[].extra` | How many values are sent beyond the placeholders. |
| `…value.type` | The PHP type of the value. |
| `…value.values`, `exhaustive` | The literal values. When `exhaustive` is false, the value can also be something else of `type`. |
| `…value.origins` | Where the unknown parts come from. See [origins](analysis.md#where-unknown-values-come-from). |
| `…value.expressions` | The PHP expressions the unknown parts are read from, such as `$teamId` or `$_GET['id']`. |
| `statements[].findings[]` | Each finding's `rule`, `severity` and `message`. |
| `problems[]` | Files that could not be analyzed, with `file` and `message`. |

### Format versions

Version 3 added `statements[].parameterSets` and `expressions` in every value, and changed `analysis.conditions` from `not-evaluated` to `fixed-only`: a branch whose condition the source fixes is no longer listed. A reader of version 2 that needs only the statements can read version 3 by ignoring the new fields.

### Reading a diff

In a pull request, look for:

- statements added or removed;
- `resolution` changing from `resolved`: the statement now depends on something the analyzer cannot follow;
- new findings, especially `external-input`;
- `searchClosed` becoming `false`: the call site may now send statements the catalog does not list;
- `parameterSets` changing: the statement text is the same, but it is now executed with different values, such as a new literal or a value now read from external input.

A statement with the same `id` and a different `site.line` is unchanged; only the code above it moved.

## HTML

`--reporter html --output DIR` writes a static site. Open `DIR/index.html` in a browser; it works from the file system, without a server or network access.

| Page | Contents |
|------|----------|
| `index.html` | Overview: the most used tables, classes and files, findings by rule, and how far the analysis got. Every count links to its statements. |
| `statements.html` | Every statement, filterable by kind, resolution, severity and text. |
| `tables.html`, `tables/` | Every table, and a page per table with the functions that use it, related tables, and its reads, writes and schema changes. |
| `namespaces.html`, `classes/` | Every namespace, and a page per class with its statements by method. |
| `files.html`, `files/` | Every file by directory, and a page per file with its statements by function. |
| `findings.html` | The functions with the most findings, and every finding by rule. |
| `statements/` | A page per statement: the formatted SQL, the SQL as written, the call site and path, tables, bound values, value candidates, findings, related statements, and the PHP source around the call. |
| `assets/` | The stylesheet, scripts and search index. |

The value candidates on a statement page are a table apart from the SQL: one row per way of executing the statement that was found, one column per placeholder, headed by the placeholder as written (with its position when the same token, such as `?`, appears more than once). A cell lists the literal values and, for a value that was not pinned down, its type, the PHP expression it is read from and where that comes from. A Notes column marks a set that is only partly known or that sends more values than there are placeholders. In a listing of statements, a statement executed with more than one set of values says how many.

Every page has a search box that finds statements by SQL, table, function, file or value candidate, such as `'banned'` or `$teamId`. SQL is formatted with [sql-formatter](https://github.com/k-kinzal/ztd-query-php/tree/main/packages/sql-formatter) when a MySQL, PostgreSQL or SQLite grammar accepts it, and shown as written otherwise. In the HTML, a gap shows the PHP variable it comes from, such as `{$sql}`, when that is known.

Reports bundle the unmodified CSS and JavaScript from [DocUI v1.2.1](https://github.com/k-kinzal/document-design/releases/tag/v1.2.1)
as `assets/document-design-v1.2.1.css` and `assets/document-design-v1.2.1.js`.
`assets/document-design-LICENSE.txt` records the release commit, fixed acquisition
URLs, SHA-256 checksums and upstream MIT license. Generation and viewing use
these local files; neither downloads a stylesheet, script or font.

Keep the whole output directory when copying or archiving a report. New output
uses v1.2.1; the package retains its v1.0.0 resources, and writing into an existing
output directory leaves older versioned assets and other unreferenced files in
place. Use a separate directory for each report to preserve its pages and search
index as well as its design assets.

Without JavaScript, the SQL, source, listings and navigation remain readable;
search, filters, sorting and theme controls require JavaScript. Printing uses a
light theme, wraps long SQL, expands disclosures and includes rows hidden by
screen filters. The browser's print dialog chooses the paper size.

The report embeds the source code around each database call and the full text of each analyzed file. Share it only where you would share the source.
