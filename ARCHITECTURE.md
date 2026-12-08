# block_le_hub_dashboard: architecture and how to add to it

The Hub dashboard is a second reader of My assessments' index. It owns no activity knowledge: everything it knows
about an assignment or a coursework comes from `block_le_dashboard_cm`, `_stu` and `_mark`, written by My
assessments' adapters. If the hub needs a fact the index lacks, the change is in My assessments (an index field and
its adapters, as HB1 to HB3 did there), never a read of an activity's tables here.

## The shape in one paragraph

`local/dashboard` decides what is shown (a person, or a view in a year), asks `local/query` for one row of counts
per assessment from the index, asks `local/rules` which group and reasons each row gets, and hands each row to
`local/row` to build. Views, notes, people and access are small modules with one job. The templates render what
`row` and `dashboard` export; the JS module filters, expands and calls the web services, which all render the same
`view` template back.

```
block_le_dashboard_cm / _stu / _mark        (My assessments' index; read only here)
        │
        ▼
classes/local/query        one aggregate per assessment: counts, send step, early, changed (SQL)
classes/local/rules        group, reasons, order (pure PHP) + the unit rules in SQL and PHP twins
classes/local/conditions   a view's tree of conditions (N1): its shape and limits, one SQL form, one PHP form
classes/local/views        saved views: life cycle, exceptions, the hub's limit and exceptions round the tree
classes/local/editor       what the view editor shows: each node's wording, count and controls, the sentence
classes/local/transfer     a view as a file and back (N8): the format, finding departments, the import report
classes/local/categories   the category tree, the hub's valid categories (C1), descendants, minimal cover (C3)
classes/local/people       Find, a person's scope, convenors, markers
classes/local/notes        hub notes
        │
        ▼
classes/local/row          one row builder: status, progress, flags, dates, people, notes, Ignore menu
classes/local/dashboard    what is shown, groups, strip, filters, editor
classes/output/dashboard   the block's renderable
classes/external/*         get_view, get_rows, refresh, save_view, ignore, add_note, find, sample, export_views,
                           import_view (all through external/base)
classes/local/testing      the one gate for test seams (slow rows), off unless PHPUnit or Behat is running
classes/admin/setting_categories   the administrator's category picker (C1)
        │
        ▼
templates/dashboard, view, group, row, rows, editor, condition (includes itself), catpicker      scss/styles.scss
amd/src/hub.js (the block: loading, filters, the editor's panel)   amd/src/conditions.js (the editor's tree,
names, samples, export and import)   amd/src/catpicker.js (both category trees)
```

## Who owns what

| Concern | Owner | Guarded by |
|---|---|---|
| Who may open the hub (D1) | `local/access.php` | `access_test` |
| What a tree of conditions may hold and what it matches (N1, N2) | `local/conditions.php` (`normalise`, `sql`, `matches`) | `conditions_test` (SQL and PHP agree for every type, negated, nested in all and any; limits) |
| Which assessments a view holds: the tree inside the hub's categories, less the exceptions (C1, P6) | `local/views.php` (`bounded`, `courses_sql`, `in_view_sql`, `course_in_view`, `cm_in_view`) | `views_test`, `conditions_test` |
| Year (by dates) (N3) | My assessments' `local/scope.php` (`in_year_sql`, `in_year`), called from `local/conditions.php` | `conditions_test` |
| Which categories are year folders (N4) | `local/categories.php` (`year_categories`) | `conditions_test` |
| Which year "Current year" is (N5) | My assessments' `local/years.php` (`default_id`) | `conditions_test` |
| Counts and samples per line (N7) | `local/views.php` (`node_sample`, `module_counts`), `external/sample.php` | `conditions_test`, `external_test` |
| How a line, a set and a view read (N6) | `local/editor.php` (`wording`, `sentence`) | `conditions_test::test_sentence_and_names` |
| A view as a file (N8) | `local/transfer.php`, `external/export_views.php`, `external/import_view.php` | `conditions_test` (round trip), `external_test`, `tests/behat/conditions.feature` |
| The upgrade that resets views (N10) | `db/upgrade.php` | `upgrade_test` |
| Counts per assessment from the index | `local/query.php` | `rules/groups_test`, `rules/rows_test` |
| Group, reasons and order (D4, D10, P9, P10) | `local/rules.php` (`classify`, `sort_key`) | `rules_test` (situation table, reason order) |
| Sent before marked, changed since sent, changed since released (D10) | `local/rules.php` (`is_*` with `*_SQL` twins) | `rules_test::test_sql_and_php_forms_agree` |
| What a row says and carries | `local/row.php` | `rules/rows_test` |
| What a page shows: person or view, year, groups, strip, Filter list | `local/dashboard.php` | `rules/*`, `external_test` |
| Find, a person's scope and status, convenors, markers | `local/people.php` | `external_test::test_find`, `rules/rows_test` |
| Hub notes (D11) | `local/notes.php`, `observer.php` | `external_test::test_add_note`, `privacy/provider_test` |
| The category tree, which categories the hub works in, descendants and the minimal cover (C1, C3, L6) | `local/categories.php` | `views_test` (cover, id-list match, every line bounded) |
| How a page loads: frame first, batches, budget (L1 to L4) | `local/dashboard.php` (`export`, `cm_list`), `external/get_rows.php`, `amd/src/hub.js` | `external_test`, `tests/behat/loading.feature` |
| The category pickers' search, tri-state ticks and indent by depth (C2, C3, N9) | `amd/src/catpicker.js`, `templates/catpicker.mustache` | `tests/behat/categories.feature`, `conditions.feature` |
| The editor in the page (N9): changing the tree at a path and saving it, names, samples, the picker dialog, export and import panels | `amd/src/conditions.js`, `templates/editor.mustache`, `templates/condition.mustache` | `tests/behat/conditions.feature` |
| The administrator's category setting (C1) | `admin/setting_categories.php` | `tests/behat/categories.feature` |
| Words AND each other (F1) | `local/conditions.php` (`code_words`, in both forms of a code line), `amd/src/hub.js` (`holdsWords`) | `views_test`, `conditions_test` |
| Test seams (slow rows) | `local/testing.php` | `tests/behat/loading.feature` |
| Settings and preferences | `local/config.php` | |
| Privacy | `privacy/provider.php` | `privacy/provider_test` |
| Colours and contrast, both colour modes (DM1) | `scss/styles.scss` maps on My assessments' `--ma-*` palette | CONTRAST.md, `tests/behat/dark-mode.feature` |
| Decision keys in comments | DECISIONS.md | `decisions_test` |

Shared with My assessments and not restated here: dates, bars, hints and popovers (`block_le_dashboard\local\output
\format`, templates `hint`, `progress`, `datedtext`, JS `tips`, `localtime`), marking rules
(`block_le_dashboard\local\view\marking_rules`: expected, counted, ready, marker), academic years and the year scope,
the index's freshness and refresh.

## Tests

- `tests/rules_test.php`, `views_test.php`, `conditions_test.php`: the pure rules, the view's bounds and the
  condition tree, on small fixtures of their own.
- `tests/rules/*_test.php`: the scope's scenarios run as PHPUnit on rendered HTML, through `hub_testcase`, which
  extends My assessments' `view_testcase` and resolves the same sentences as the Behat context. A scenario that
  needs a module that is not installed (coursework) skips.
- `tests/behat/*.feature`: the same scenarios in a browser. Steps that write go through
  `block_le_hub_dashboard_sentences` in `tests/generator/lib.php`, so Behat and PHPUnit write identically.
- `access_test`, `external_test`, `privacy/provider_test`, `upgrade_test`, `decisions_test`.

## Adding a condition type

1. Add it to `conditions::TYPES`, to `normalise_node()` (what its values may be), and to `line_sql()` and
   `line_matches()` side by side. If the rule already has an owner (a year, a category), call the owner.
2. Add its wording to `editor::wording()` and its `cond_<type>` and `sentence_<type>` strings; if it needs a new
   kind of control, add it to `templates/condition.mustache` and the matching `data-action` in `conditions.js`.
3. Add how it travels to `transfer::node_out()` and `node_in()`, with a report line for what is not found.
4. Add it to `conditions_test::test_sql_and_php_forms_agree` and a scenario to `tests/behat/conditions.feature`.

## Adding a reason

1. Add it to `rules::REASONS` in group order, and to `classify()`.
2. If it reads the index, add the count to `query::aggregates()`; if it is a per-unit rule, add the `is_*` method
   and its `*_SQL` twin side by side and extend `rules_test::test_sql_and_php_forms_agree`.
3. Add `reason_<key>` to the language file. Reasons carry no colour of their own since beta3 (R1): the group's
   band does.
4. Add a row to `rules_test::situations()` and to the group outline in `tests/behat/groups.feature`.
