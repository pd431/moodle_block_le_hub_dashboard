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

/**
 * Saved views (D6, P6, P7, P10, N1): personal trees of conditions, with the modules taken out and assessments
 * ignored from a row, each with its allocation window. This class owns the views' storage and puts a view's parts
 * together: what its conditions match (local/conditions), inside the hub's categories (C1), less its exceptions.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class views {
    /** The views table. */
    const TABLE = 'block_le_hub_dashboard_view';
    /** The exceptions table. */
    const RULES = 'block_le_hub_dashboard_rule';

    /** Exception kinds: a module taken out, an assessment ignored. */
    const KINDS = ['outcourse', 'outcm'];

    /**
     * A user's views, by name, each with its conditions (tree) and its exceptions grouped by kind.
     *
     * @param int $userid
     * @return \stdClass[] Keyed by id.
     */
    public static function all(int $userid): array {
        global $DB;
        $views = $DB->get_records(self::TABLE, ['userid' => $userid], 'name ASC, id ASC');
        if (!$views) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($views), SQL_PARAMS_NAMED);
        $rules = $DB->get_records_select(self::RULES, "viewid $insql", $params, 'id ASC');
        foreach ($views as $view) {
            $view->tree = conditions::decode($view->conditions);
            unset($view->conditions);
            foreach (self::KINDS as $kind) {
                $view->$kind = [];
            }
        }
        foreach ($rules as $rule) {
            if (in_array($rule->kind, self::KINDS, true)) {
                $views[$rule->viewid]->{$rule->kind}[] = (int)$rule->value;
            }
        }
        return $views;
    }

    /**
     * One of a user's views.
     *
     * @param int $id
     * @param int $userid
     * @return \stdClass|null
     */
    public static function get(int $id, int $userid): ?\stdClass {
        return self::all($userid)[$id] ?? null;
    }

    /**
     * The view a user has open: the one they last used, else their first.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function current(int $userid): ?\stdClass {
        $all = self::all($userid);
        $saved = (int)config::preference('view', $userid, 0);
        if ($saved && isset($all[$saved])) {
            return $all[$saved];
        }
        return $all ? reset($all) : null;
    }

    /**
     * Creates a view: with no conditions, which shows nothing, or as a copy of another of the user's views with
     * its conditions, their names and its exceptions.
     *
     * @param int $userid
     * @param string $name
     * @param int|null $copyof
     * @param array|null $tree Conditions to start with (an import), already normalised.
     * @param int|null $allocdays The allocation window, when not the source's or the site's.
     * @return int The new view's id.
     */
    public static function create(
        int $userid,
        string $name,
        ?int $copyof = null,
        ?array $tree = null,
        ?int $allocdays = null
    ): int {
        global $DB;
        $source = $copyof ? self::get($copyof, $userid) : null;
        $now = time();
        $id = $DB->insert_record(self::TABLE, (object)[
            'userid' => $userid,
            'name' => \core_text::substr(trim($name), 0, 255),
            'allocdays' => $allocdays ?? ($source ? (int)$source->allocdays : config::alloc_days()),
            'conditions' => json_encode($tree ?? ($source ? $source->tree : conditions::blank())),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        if ($source) {
            foreach (self::KINDS as $kind) {
                foreach ($source->$kind as $value) {
                    $DB->insert_record(self::RULES, (object)['viewid' => $id, 'kind' => $kind, 'value' => (string)$value]);
                }
            }
        }
        return (int)$id;
    }

    /**
     * Renames a view.
     *
     * @param int $id
     * @param int $userid
     * @param string $name
     */
    public static function rename(int $id, int $userid, string $name): void {
        global $DB;
        self::own($id, $userid);
        $DB->update_record(self::TABLE, (object)['id' => $id, 'name' => \core_text::substr(trim($name), 0, 255),
            'timemodified' => time()]);
    }

    /**
     * Deletes a view and its exceptions.
     *
     * @param int $id
     * @param int $userid
     */
    public static function delete(int $id, int $userid): void {
        global $DB;
        self::own($id, $userid);
        $DB->delete_records(self::RULES, ['viewid' => $id]);
        $DB->delete_records(self::TABLE, ['id' => $id]);
        if ((int)config::preference('view', $userid, 0) === $id) {
            unset_user_preference('block_le_hub_dashboard_view', $userid);
        }
    }

    /**
     * Sets a view's allocation window (P10).
     *
     * @param int $id
     * @param int $userid
     * @param int $days
     */
    public static function set_alloc_days(int $id, int $userid, int $days): void {
        global $DB;
        self::own($id, $userid);
        $DB->update_record(self::TABLE, (object)['id' => $id, 'allocdays' => max(0, $days), 'timemodified' => time()]);
    }

    /**
     * Replaces a view's conditions (N1), leaving its exceptions.
     *
     * @param int $id
     * @param int $userid
     * @param array $tree As the editor sends it; conditions::normalise() decides what is kept.
     */
    public static function set_conditions(int $id, int $userid, array $tree): void {
        global $DB;
        self::own($id, $userid);
        $DB->update_record(self::TABLE, (object)['id' => $id, 'conditions' => json_encode(conditions::normalise($tree)),
            'timemodified' => time()]);
    }

    /**
     * Takes a module or an assessment out of a view (P6).
     *
     * @param int $id
     * @param int $userid
     * @param string $kind outcourse or outcm
     * @param int $value A course id or a course module id.
     */
    public static function add_exception(int $id, int $userid, string $kind, int $value): void {
        global $DB;
        self::own($id, $userid);
        if (!in_array($kind, self::KINDS, true)) {
            throw new \coding_exception("Not an exception kind: $kind");
        }
        if (!$DB->record_exists(self::RULES, ['viewid' => $id, 'kind' => $kind, 'value' => (string)$value])) {
            $DB->insert_record(self::RULES, (object)['viewid' => $id, 'kind' => $kind, 'value' => (string)$value]);
        }
    }

    /**
     * Puts a module or an assessment back.
     *
     * @param int $id
     * @param int $userid
     * @param string $kind
     * @param int $value
     */
    public static function remove_exception(int $id, int $userid, string $kind, int $value): void {
        global $DB;
        self::own($id, $userid);
        $DB->delete_records(self::RULES, ['viewid' => $id, 'kind' => $kind, 'value' => (string)$value]);
    }

    /**
     * Checks a view is the user's.
     *
     * @param int $id
     * @param int $userid
     */
    protected static function own(int $id, int $userid): void {
        global $DB;
        if (!$DB->record_exists(self::TABLE, ['id' => $id, 'userid' => $userid])) {
            throw new \moodle_exception('invalidrecord', 'error', '', self::TABLE);
        }
    }

    /**
     * SQL on the assessment index (by alias) for the assessments in a view: what its conditions match, inside the
     * hub's categories, less the modules taken out and the assessments ignored. A view with no lines matches
     * nothing.
     *
     * A view whose conditions ask only about the module keeps the id-list form the planner likes (L6); one with a
     * "Year (by dates)" line is asked row by row, since that line is true of an assessment, not of a module (N3).
     *
     * @param \stdClass $view As all() returns.
     * @param string $alias The index cm alias.
     * @param int|null $now
     * @return array [sql, params]
     */
    public static function in_view_sql(\stdClass $view, string $alias = 'c', ?int $now = null): array {
        global $DB;
        if (conditions::has_type($view->tree, ['dateyear'])) {
            [$where, $params] = self::courses_sql($view, $now, $alias);
            $sql = "EXISTS (SELECT 1 FROM {course} co WHERE co.id = $alias.courseid AND $where)";
        } else {
            [$where, $params] = self::courses_sql($view, $now);
            $sql = "$alias.courseid IN (SELECT co.id FROM {course} co WHERE $where)";
        }
        if ($view->outcm) {
            [$insql, $inparams] = $DB->get_in_or_equal($view->outcm, SQL_PARAMS_NAMED, 'hx' . count($params), false);
            $sql .= " AND $alias.cmid $insql";
            $params += $inparams;
        }
        return [$sql, $params];
    }

    /**
     * SQL on the course table (alias co) for the courses a view holds: the one statement of a view's parts, which
     * in_view_sql() and module_counts() both use.
     *
     * @param \stdClass $view As all() returns.
     * @param int|null $now
     * @param string|null $cm The index row's alias when the question is asked of one assessment, else null.
     * @return array [sql, params]
     */
    public static function courses_sql(\stdClass $view, ?int $now = null, ?string $cm = null): array {
        [$where, $params] = conditions::sql($view->tree, $now ?? time(), 'co', $cm);
        return self::bounded($where, $params, $view->outcourse);
    }

    /**
     * Keeps a course match inside the categories the hub works in (C1) and takes off the modules taken out.
     *
     * @param string $where SQL on the course table, alias co.
     * @param array $params
     * @param int[] $outcourse
     * @return array [sql, params]
     */
    public static function bounded(string $where, array $params, array $outcourse = []): array {
        global $DB;
        static $n = 0;
        $p = 'hv' . ++$n;
        $where = "($where)";
        if ($limit = categories::limit_sql('co', $p . 'u')) {
            $where .= ' AND ' . $limit[0];
            $params += $limit[1];
        }
        if ($outcourse) {
            [$insql, $inparams] = $DB->get_in_or_equal($outcourse, SQL_PARAMS_NAMED, $p . 'o', false);
            $where .= " AND co.id $insql";
            $params += $inparams;
        }
        return [$where, $params];
    }

    /**
     * Whether a course is in a view, as in_view_sql() without the ignored assessments: inside the hub's categories
     * (C1), matched by the conditions, and not taken out.
     *
     * @param \stdClass $view
     * @param \stdClass $course id, shortname
     * @param string $categorypath The course category's path (/1/5/9).
     * @param \stdClass|null $cm The index row, when the question is asked of one assessment.
     * @param int|null $now
     * @return bool
     */
    public static function course_in_view(
        \stdClass $view,
        \stdClass $course,
        string $categorypath,
        ?\stdClass $cm = null,
        ?int $now = null
    ): bool {
        if (in_array((int)$course->id, $view->outcourse)) {
            return false;
        }
        $ids = array_map('intval', array_filter(explode('/', $categorypath)));
        if (!categories::inside((int)end($ids))) {
            return false;
        }
        return conditions::matches($view->tree, $now ?? time(), $course, $ids, $cm);
    }

    /**
     * Whether an assessment is in a view, as in_view_sql().
     *
     * @param \stdClass $view
     * @param \stdClass $course
     * @param string $categorypath
     * @param int $cmid
     * @param \stdClass|null $cm The index row, for a view with a "Year (by dates)" line.
     * @param int|null $now
     * @return bool
     */
    public static function cm_in_view(
        \stdClass $view,
        \stdClass $course,
        string $categorypath,
        int $cmid,
        ?\stdClass $cm = null,
        ?int $now = null
    ): bool {
        return !in_array($cmid, $view->outcm) && self::course_in_view($view, $course, $categorypath, $cm, $now);
    }

    /**
     * How many modules the view holds, and how many there are: "1 of 13 modules" (P7).
     *
     * @param \stdClass $view
     * @param int|null $now
     * @return int[] [in the view, all]
     */
    public static function module_counts(\stdClass $view, ?int $now = null): array {
        global $DB;
        [$where, $params] = self::courses_sql($view, $now);
        $total = $DB->count_records_select('course', 'id <> :site', ['site' => SITEID]);
        $in = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {course} co WHERE co.id <> :site AND $where",
            $params + ['site' => SITEID]
        );
        return [$in, $total];
    }

    /**
     * How many modules one node of a view's conditions matches on its own, inside the hub's categories, and a
     * few of their codes (N7).
     *
     * @param array $node
     * @param int $now
     * @param int $sample How many codes to return.
     * @return array [count, codes]
     */
    public static function node_sample(array $node, int $now, int $sample = 0): array {
        global $DB;
        [$where, $params] = conditions::sql($node, $now);
        [$where, $params] = self::bounded($where, $params);
        $params += ['site' => SITEID];
        $count = $DB->count_records_sql("SELECT COUNT(1) FROM {course} co WHERE co.id <> :site AND $where", $params);
        $codes = [];
        if ($sample && $count) {
            $codes = array_values($DB->get_records_sql_menu(
                "SELECT co.id, co.shortname FROM {course} co WHERE co.id <> :site AND $where ORDER BY co.shortname ASC",
                $params,
                0,
                $sample
            ));
        }
        return [$count, $codes];
    }

    /**
     * The category tree for the editor's department picker: inside the hub's categories (C1), in the site's order.
     *
     * @return array[] [id, name, depth, parent]
     */
    public static function categories(): array {
        return categories::tree(true);
    }

    /**
     * The id numbers and short names of the courses a view names (modules taken out, single modules), for the
     * editor.
     *
     * @param int[] $courseids
     * @return string[] id => code
     */
    public static function course_codes(array $courseids): array {
        return \block_le_dashboard\local\output\format::course_names(array_map('intval', $courseids));
    }
}
