<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace block_le_hub_dashboard\local;

use block_le_dashboard\local\scope;
use block_le_dashboard\local\years;

/**
 * A view's conditions (N1): a tree of sets ("all" or "any" of what they hold) and lines (a department, a year, a
 * module code, a single module), each "must" or "must not" and each with an optional name (N6). This class owns
 * the tree's shape and limits, and what it matches, in an SQL form for the index query and a PHP form for one
 * course or assessment; conditions_test holds the two to each other.
 *
 * A set is ['op' => 'all'|'any', 'not' => bool, 'name' => string, 'items' => node[]]; a line is
 * ['type' => one of TYPES, 'not' => bool, 'name' => string, 'values' => array, 'missing' => string]. "missing" is
 * what an imported line named that this site does not have (N8); such a line matches nothing.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class conditions {
    /** Line types (N2 to N4), in the order the editor offers them. */
    const TYPES = ['dept', 'catyear', 'dateyear', 'starts', 'contains', 'module'];
    /** The two year types, whose values are academic year ids or CURRENT. */
    const YEARS = ['catyear', 'dateyear'];
    /** The year value that moves on by itself (N5). */
    const CURRENT = 'current';
    /** How deep sets may nest, the outermost counted (N1). */
    const MAX_DEPTH = 4;
    /** How many lines a view may hold (N1). */
    const MAX_LINES = 50;
    /** How long a name may be (N6). */
    const MAX_NAME = 100;

    /**
     * What a new view holds: one empty "any" set, which matches nothing.
     *
     * @return array
     */
    public static function blank(): array {
        return ['op' => 'any', 'not' => false, 'name' => '', 'items' => []];
    }

    /**
     * Whether a node is a set.
     *
     * @param array $node
     * @return bool
     */
    public static function is_set(array $node): bool {
        return array_key_exists('items', $node);
    }

    /**
     * A stored tree, read back; a view with none, or one that no longer reads, is blank.
     *
     * @param string|null $json
     * @return array
     */
    public static function decode(?string $json): array {
        $tree = $json ? json_decode($json, true) : null;
        return is_array($tree) && isset($tree['items']) && is_array($tree['items']) ? $tree : self::blank();
    }

    /**
     * A tree as it is saved: known types and operators only, names trimmed, departments as their minimal cover
     * (C3), a module given by its code turned into its id, and the limits kept (N1).
     *
     * @param array $tree
     * @return array
     * @throws \moodle_exception When the tree is too deep, holds too many lines, or names a module code nobody has.
     */
    public static function normalise(array $tree): array {
        if (!self::is_set($tree)) {
            throw new \invalid_parameter_exception('A view starts with a set');
        }
        $tree = self::normalise_node($tree, 1);
        if (self::lines($tree) > self::MAX_LINES) {
            throw new \moodle_exception('conditions_toomany', 'block_le_hub_dashboard', '', self::MAX_LINES);
        }
        return $tree;
    }

    /**
     * One node, normalised.
     *
     * @param array $node
     * @param int $depth The depth of the set this node is, or sits in.
     * @return array
     */
    protected static function normalise_node(array $node, int $depth): array {
        $name = \core_text::substr(trim(clean_param((string)($node['name'] ?? ''), PARAM_TEXT)), 0, self::MAX_NAME);
        $not = !empty($node['not']);
        if (self::is_set($node)) {
            if ($depth > self::MAX_DEPTH) {
                throw new \moodle_exception('conditions_toodeep', 'block_le_hub_dashboard', '', self::MAX_DEPTH);
            }
            $items = [];
            foreach (is_array($node['items']) ? $node['items'] : [] as $item) {
                if (is_array($item)) {
                    $items[] = self::normalise_node($item, self::is_set($item) ? $depth + 1 : $depth);
                }
            }
            return ['op' => ($node['op'] ?? '') === 'all' ? 'all' : 'any', 'not' => $not, 'name' => $name, 'items' => $items];
        }
        $type = (string)($node['type'] ?? '');
        if (!in_array($type, self::TYPES, true)) {
            throw new \invalid_parameter_exception("Not a condition type: $type");
        }
        $values = array_values(is_array($node['values'] ?? null) ? $node['values'] : []);
        $missing = \core_text::substr(trim(clean_param((string)($node['missing'] ?? ''), PARAM_TEXT)), 0, 255);
        if ($type === 'dept') {
            $values = categories::cover(array_filter(array_map('intval', $values), fn($id) => $id > 0));
        } else if (in_array($type, self::YEARS, true)) {
            $values = array_values(array_unique(array_filter(array_map(
                fn($v) => $v === self::CURRENT ? self::CURRENT : (int)$v,
                $values
            ))));
        } else if ($type === 'module') {
            $values = self::module_id($values[0] ?? '');
        } else {
            $text = \core_text::substr(trim((string)($values[0] ?? '')), 0, 255);
            $values = $text === '' ? [] : [$text];
        }
        $line = ['type' => $type, 'not' => $not, 'name' => $name, 'values' => $values];
        if ($missing !== '' && !$values) {
            $line['missing'] = $missing;
        }
        return $line;
    }

    /**
     * A single module's value: its course id, from an id or from its code (short name, case-insensitive).
     *
     * @param mixed $value
     * @return int[] One id, or none for an empty value.
     * @throws \moodle_exception When no module has the code.
     */
    protected static function module_id($value): array {
        global $DB;
        // A number is the module's id (what a saved line holds); text is a code as someone typed it.
        if (is_int($value)) {
            return $DB->record_exists('course', ['id' => $value]) ? [$value] : [];
        }
        $value = trim((string)$value);
        if ($value === '') {
            return [];
        }
        $id = $DB->get_field_select(
            'course',
            'id',
            $DB->sql_equal('shortname', ':code', false),
            ['code' => $value],
            IGNORE_MULTIPLE
        );
        if (!$id && ctype_digit($value) && $DB->record_exists('course', ['id' => (int)$value])) {
            // No module has these digits as its code: an id that arrived as text.
            $id = (int)$value;
        }
        if (!$id) {
            throw new \moodle_exception('editor_nocode', 'block_le_hub_dashboard', '', $value);
        }
        return [(int)$id];
    }

    /**
     * How many lines a tree holds.
     *
     * @param array $node
     * @return int
     */
    public static function lines(array $node): int {
        if (!self::is_set($node)) {
            return 1;
        }
        return array_sum(array_map([self::class, 'lines'], $node['items']));
    }

    /**
     * Whether a tree holds a line of one of some types.
     *
     * @param array $node
     * @param string[] $types
     * @return bool
     */
    public static function has_type(array $node, array $types): bool {
        if (!self::is_set($node)) {
            return in_array($node['type'], $types, true);
        }
        foreach ($node['items'] as $item) {
            if (self::has_type($item, $types)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The node at a path: "" is the tree itself, "0.2" the third item of its first item.
     *
     * @param array $tree
     * @param string $path
     * @return array|null
     */
    public static function at(array $tree, string $path): ?array {
        $node = $tree;
        foreach ($path === '' ? [] : explode('.', $path) as $i) {
            if (!self::is_set($node) || !isset($node['items'][(int)$i])) {
                return null;
            }
            $node = $node['items'][(int)$i];
        }
        return $node;
    }

    /**
     * The academic years a year line names, "current" resolved (N5). A year the site no longer has is left out.
     *
     * @param array $values Year ids and CURRENT.
     * @param int $now
     * @return \stdClass[] By id.
     */
    public static function years(array $values, int $now): array {
        $out = [];
        foreach ($values as $value) {
            $id = $value === self::CURRENT ? years::default_id($now) : (int)$value;
            if ($id && !isset($out[$id]) && ($year = years::get($id))) {
                $out[$id] = $year;
            }
        }
        return $out;
    }

    /**
     * SQL for what a node matches, on the course table and, when given, on one index row of that course.
     *
     * Without an index row the question is asked of a module (counts, samples): a "Year (by dates)" line then
     * holds when the module's dates belong to the year or any of its indexed assessments does.
     *
     * @param array $node
     * @param int $now
     * @param string $co The course table's alias.
     * @param string|null $c The index row's alias (block_le_dashboard_cm), or null for a module on its own.
     * @return array [sql, params]
     */
    public static function sql(array $node, int $now, string $co = 'co', ?string $c = null): array {
        [$sql, $params] = self::node_sql($node, $now, $co, $c);
        return [$sql ?? '1 = 0', $params];
    }

    /**
     * SQL for one node; null for an empty set, which matches nothing whether or not it is negated.
     *
     * @param array $node
     * @param int $now
     * @param string $co
     * @param string|null $c
     * @return array [sql or null, params]
     */
    protected static function node_sql(array $node, int $now, string $co, ?string $c): array {
        if (self::is_set($node)) {
            $parts = [];
            $params = [];
            foreach ($node['items'] as $item) {
                [$sql, $itemparams] = self::node_sql($item, $now, $co, $c);
                if ($sql !== null) {
                    $parts[] = $sql;
                    $params += $itemparams;
                }
            }
            if (!$parts) {
                return [null, []];
            }
            $sql = '(' . implode($node['op'] === 'all' ? ' AND ' : ' OR ', $parts) . ')';
        } else {
            [$sql, $params] = self::line_sql($node, $now, $co, $c);
        }
        // A null inside (an assessment with no due date, say) must count as "does not match", as the PHP twin does.
        return [$node['not'] ? "(CASE WHEN $sql THEN 1 ELSE 0 END) = 0" : $sql, $params];
    }

    /**
     * SQL for one line, not yet negated.
     *
     * @param array $line
     * @param int $now
     * @param string $co
     * @param string|null $c
     * @return array [sql, params]
     */
    protected static function line_sql(array $line, int $now, string $co, ?string $c): array {
        global $DB;
        static $n = 0;
        $p = 'hc' . ++$n;
        $values = $line['values'];
        switch ($line['type']) {
            case 'dept':
                // The category and everything under it (D3), as an id list so the planner can use the index (L6).
                return self::in_sql("$co.category", categories::with_descendants($values), $p);
            case 'catyear':
                $ids = [];
                $folders = categories::year_categories();
                foreach (self::years($values, $now) as $id => $year) {
                    $ids = array_merge($ids, $folders[$id] ?? []);
                }
                return self::in_sql("$co.category", categories::with_descendants($ids), $p);
            case 'dateyear':
                // My assessments' rule (EC3), not restated: asked of the index row, or of any of the module's rows.
                $ors = [];
                $params = [];
                foreach (array_values(self::years($values, $now)) as $i => $year) {
                    if ($c !== null) {
                        [$sql, $yearparams] = scope::in_year_sql($c, $year);
                    } else {
                        [$insql, $yearparams] = scope::in_year_sql("{$p}x$i", $year);
                        $sql = '(' . scope::year_sql($co, "{$p}y$i") . " OR EXISTS (SELECT 1 FROM {block_le_dashboard_cm} {$p}x$i
                            WHERE {$p}x$i.courseid = $co.id AND $insql))";
                        $yearparams += scope::year_params($year, "{$p}y$i");
                    }
                    $ors[] = $sql;
                    $params += $yearparams;
                }
                return $ors ? ['(' . implode(' OR ', $ors) . ')', $params] : ['1 = 0', []];
            case 'module':
                return self::in_sql("$co.id", $values, $p);
            default:
                // A code line's words all have to match (F1): "starts with" applies to the first word.
                $ands = [];
                $params = [];
                foreach (self::code_words((string)($values[0] ?? '')) as $i => $word) {
                    $ands[] = $DB->sql_like("$co.shortname", ":{$p}w$i", false, false);
                    $params["{$p}w$i"] = ($line['type'] === 'starts' && $i === 0 ? '' : '%') . $DB->sql_like_escape($word) . '%';
                }
                return $ands ? ['(' . implode(' AND ', $ands) . ')', $params] : ['1 = 0', []];
        }
    }

    /**
     * "column IN (ids)", or nothing when there are no ids.
     *
     * @param string $column
     * @param int[] $ids
     * @param string $prefix
     * @return array [sql, params]
     */
    protected static function in_sql(string $column, array $ids, string $prefix): array {
        global $DB;
        if (!$ids) {
            return ['1 = 0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $ids), SQL_PARAMS_NAMED, $prefix . 'i');
        return ["$column $insql", $params];
    }

    /**
     * The words of a code line (F1).
     *
     * @param string $text
     * @return string[]
     */
    public static function code_words(string $text): array {
        return array_values(array_filter(preg_split('/\s+/', trim($text)), 'strlen'));
    }

    /**
     * The PHP twin of sql(): whether a node matches one course and, when given, one of its index rows.
     *
     * @param array $node
     * @param int $now
     * @param \stdClass $course id, shortname.
     * @param int[] $catids The course's category and its ancestors.
     * @param \stdClass|null $cm The index row (courseid, due, latestdue), or null for the module on its own.
     * @return bool
     */
    public static function matches(array $node, int $now, \stdClass $course, array $catids, ?\stdClass $cm = null): bool {
        return self::node_matches($node, $now, $course, $catids, $cm) ?? false;
    }

    /**
     * One node's match; null for an empty set.
     *
     * @param array $node
     * @param int $now
     * @param \stdClass $course
     * @param int[] $catids
     * @param \stdClass|null $cm
     * @return bool|null
     */
    protected static function node_matches(array $node, int $now, \stdClass $course, array $catids, ?\stdClass $cm): ?bool {
        if (self::is_set($node)) {
            $results = [];
            foreach ($node['items'] as $item) {
                $result = self::node_matches($item, $now, $course, $catids, $cm);
                if ($result !== null) {
                    $results[] = $result;
                }
            }
            if (!$results) {
                return null;
            }
            $match = $node['op'] === 'all' ? !in_array(false, $results, true) : in_array(true, $results, true);
        } else {
            $match = self::line_matches($node, $now, $course, $catids, $cm);
        }
        return $node['not'] ? !$match : $match;
    }

    /**
     * One line's match, not yet negated.
     *
     * @param array $line
     * @param int $now
     * @param \stdClass $course
     * @param int[] $catids
     * @param \stdClass|null $cm
     * @return bool
     */
    protected static function line_matches(array $line, int $now, \stdClass $course, array $catids, ?\stdClass $cm): bool {
        global $DB;
        $values = $line['values'];
        switch ($line['type']) {
            case 'dept':
                return (bool)array_intersect(array_map('intval', $values), $catids);
            case 'catyear':
                $folders = categories::year_categories();
                foreach (self::years($values, $now) as $id => $year) {
                    if (array_intersect($folders[$id] ?? [], $catids)) {
                        return true;
                    }
                }
                return false;
            case 'dateyear':
                foreach (self::years($values, $now) as $year) {
                    $belongs = array_map('intval', $DB->get_fieldset_select(
                        'course',
                        'id',
                        'id = :id AND ' . scope::year_sql('{course}', 'hy'),
                        ['id' => $course->id] + scope::year_params($year, 'hy')
                    ));
                    $rows = $cm ? [$cm] : $DB->get_records('block_le_dashboard_cm', ['courseid' => $course->id]);
                    if ($belongs) {
                        return true;
                    }
                    foreach ($rows as $row) {
                        if (scope::in_year($row, $belongs, $year)) {
                            return true;
                        }
                    }
                }
                return false;
            case 'module':
                return in_array((int)$course->id, array_map('intval', $values), true);
            default:
                $code = \core_text::strtolower($course->shortname);
                $words = self::code_words((string)($values[0] ?? ''));
                foreach ($words as $i => $word) {
                    $word = \core_text::strtolower($word);
                    $first = $line['type'] === 'starts' && $i === 0;
                    if (!($first ? str_starts_with($code, $word) : str_contains($code, $word))) {
                        return false;
                    }
                }
                return (bool)$words;
        }
    }
}
