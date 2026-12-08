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

use block_le_dashboard\local\years;

/**
 * Moving views between people and sites (N8): a view written out as a file that names its departments by ID
 * number and path, its modules by code and its years by label, and read back in as a new view with a report of
 * what was found. Nothing in a file is trusted: what is read goes through conditions::normalise() like any save.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class transfer {
    /** The format name of one view, and of a list of views. */
    const FORMAT = 'block_le_hub_dashboard/view';
    /** The format name of a file holding several views. */
    const FORMAT_LIST = 'block_le_hub_dashboard/views';
    /** The format's version. */
    const VERSION = 1;
    /** The biggest file read, in bytes. */
    const MAX_BYTES = 262144;
    /** The component, for strings. */
    const C = 'block_le_hub_dashboard';

    /**
     * One view as a file's contents.
     *
     * @param \stdClass $view As views::all() returns.
     * @return array
     */
    public static function export(\stdClass $view): array {
        return ['format' => self::FORMAT, 'version' => self::VERSION] + self::view_out($view);
    }

    /**
     * Every view of a user's as one file's contents.
     *
     * @param int $userid
     * @return array
     */
    public static function export_all(int $userid): array {
        return ['format' => self::FORMAT_LIST, 'version' => self::VERSION,
            'views' => array_values(array_map([self::class, 'view_out'], views::all($userid)))];
    }

    /**
     * A view's own part of a file.
     *
     * @param \stdClass $view
     * @return array
     */
    protected static function view_out(\stdClass $view): array {
        return ['name' => $view->name, 'allocdays' => (int)$view->allocdays, 'conditions' => self::node_out($view->tree)];
    }

    /**
     * A category's path of names from the top, "Faculty of Science / Biosciences".
     *
     * @param int $id
     * @return string
     */
    protected static function category_path(int $id): string {
        $all = categories::all();
        $names = [];
        while ($id && isset($all[$id])) {
            array_unshift($names, $all[$id]->name);
            $id = (int)$all[$id]->parent;
        }
        return implode(' / ', $names);
    }

    /**
     * One node as a file holds it.
     *
     * @param array $node
     * @return array
     */
    protected static function node_out(array $node): array {
        global $DB;
        $out = [];
        if (($node['name'] ?? '') !== '') {
            $out['name'] = $node['name'];
        }
        $out['must'] = empty($node['not']) ? 'must' : 'must not';
        if (conditions::is_set($node)) {
            return $out + ['match' => $node['op'], 'of' => array_map([self::class, 'node_out'], $node['items'])];
        }
        $out['type'] = $node['type'];
        $values = $node['values'];
        switch ($node['type']) {
            case 'dept':
                $out['departments'] = [];
                foreach ($values as $id) {
                    $out['departments'][] = [
                        'idnumber' => (string)$DB->get_field('course_categories', 'idnumber', ['id' => $id]),
                        'path' => self::category_path((int)$id),
                    ];
                }
                break;
            case 'catyear':
            case 'dateyear':
                $out['years'] = array_values(array_filter(array_map(
                    fn($v) => $v === conditions::CURRENT ? conditions::CURRENT : (years::get((int)$v)->label ?? null),
                    $values
                )));
                break;
            case 'module':
                $out['module'] = $values ? (string)$DB->get_field('course', 'shortname', ['id' => $values[0]]) : '';
                break;
            default:
                $out['text'] = (string)($values[0] ?? '');
        }
        if (!empty($node['missing'])) {
            $out['missing'] = $node['missing'];
        }
        return $out;
    }

    /**
     * Reads a file's contents: the views it holds, each ready to save, and what was found for each.
     *
     * @param string $json
     * @param int $userid Whose views they will be, for a name that is free.
     * @return array ok (bool), report (array of [status => ok|warn|bad, text]), views (array of [name, allocdays,
     *     tree]).
     */
    public static function read(string $json, int $userid): array {
        $refused = fn(string $key) => ['ok' => false, 'views' => [],
            'report' => [['status' => 'bad', 'text' => get_string($key, self::C)]]];
        if (strlen($json) > self::MAX_BYTES) {
            return $refused('transfer_toobig');
        }
        $data = json_decode($json, true);
        $format = is_array($data) ? ($data['format'] ?? '') : '';
        if ($format === self::FORMAT) {
            $list = [$data];
        } else if ($format === self::FORMAT_LIST && is_array($data['views'] ?? null)) {
            $list = $data['views'];
        } else {
            return $refused('transfer_notaview');
        }
        $taken = array_map(fn($v) => $v->name, views::all($userid));
        $views = [];
        $report = [];
        foreach ($list as $item) {
            if (!is_array($item) || !is_array($item['conditions'] ?? null) || !isset($item['conditions']['of'])) {
                return $refused('transfer_notaview');
            }
            $found = [];
            try {
                $tree = conditions::normalise(self::node_in($item['conditions'], $found));
            } catch (\moodle_exception $e) {
                return ['ok' => false, 'views' => [], 'report' => [['status' => 'bad', 'text' => $e->getMessage()]]];
            }
            $name = self::free_name(clean_param((string)($item['name'] ?? ''), PARAM_TEXT), $taken);
            $taken[] = $name;
            $views[] = ['name' => $name, 'allocdays' => max(0, min(365, (int)($item['allocdays'] ?? config::alloc_days()))),
                'tree' => $tree];
            $report[] = ['status' => 'ok', 'text' => get_string('transfer_r_new', self::C, $name)];
            $report[] = ['status' => 'ok', 'text' => get_string(
                'transfer_r_lines',
                self::C,
                ['lines' => conditions::lines($tree), 'sets' => self::sets($tree)]
            )];
            $report = array_merge($report, $found);
        }
        if (!$views) {
            return $refused('transfer_notaview');
        }
        return ['ok' => true, 'views' => $views, 'report' => $report];
    }

    /**
     * Saves what read() returned as new views of a user's.
     *
     * @param array $views
     * @param int $userid
     * @return int The first new view's id.
     */
    public static function save(array $views, int $userid): int {
        global $DB;
        $first = 0;
        $transaction = $DB->start_delegated_transaction();
        foreach ($views as $view) {
            $id = views::create($userid, $view['name'], null, $view['tree'], $view['allocdays']);
            $first = $first ?: $id;
        }
        $transaction->allow_commit();
        return $first;
    }

    /**
     * A name no view of the user's has: the name itself, else "Name (2)", "Name (3)" and so on.
     *
     * @param string $name
     * @param string[] $taken
     * @return string
     */
    protected static function free_name(string $name, array $taken): string {
        $name = trim($name) !== '' ? \core_text::substr(trim($name), 0, 240) : get_string('newview_name', self::C);
        $try = $name;
        for ($n = 2; in_array($try, $taken, true); $n++) {
            $try = get_string('transfer_copyname', self::C, ['name' => $name, 'n' => $n]);
        }
        return $try;
    }

    /**
     * How many sets a tree holds, itself counted.
     *
     * @param array $node
     * @return int
     */
    protected static function sets(array $node): int {
        if (!conditions::is_set($node)) {
            return 0;
        }
        return 1 + array_sum(array_map([self::class, 'sets'], $node['items']));
    }

    /**
     * One node of a file as conditions::normalise() takes it, noting what this site does not have.
     *
     * @param array $node
     * @param array $report Added to: [status, text] for each thing found another way or not found.
     * @return array
     */
    protected static function node_in(array $node, array &$report): array {
        global $DB;
        $out = ['name' => (string)($node['name'] ?? ''), 'not' => ($node['must'] ?? 'must') !== 'must'];
        if (isset($node['of'])) {
            $items = [];
            foreach (is_array($node['of']) ? $node['of'] : [] as $item) {
                if (is_array($item)) {
                    $items[] = self::node_in($item, $report);
                }
            }
            return $out + ['op' => ($node['match'] ?? '') === 'all' ? 'all' : 'any', 'items' => $items];
        }
        $type = (string)($node['type'] ?? '');
        $out += ['type' => $type, 'values' => []];
        $missing = [];
        $note = function (string $status, string $key, string $what) use (&$report) {
            $report[] = ['status' => $status, 'text' => get_string($key, self::C, clean_param($what, PARAM_TEXT))];
        };
        switch ($type) {
            case 'dept':
                foreach (is_array($node['departments'] ?? null) ? $node['departments'] : [] as $dept) {
                    $idnumber = trim((string)($dept['idnumber'] ?? ''));
                    $path = trim((string)($dept['path'] ?? ''));
                    $parts = explode(' / ', $path);
                    $label = end($parts) ?: $idnumber;
                    $bypath = self::category_by_path($path);
                    $byid = $idnumber !== '' ? (int)$DB->get_field(
                        'course_categories',
                        'id',
                        ['idnumber' => $idnumber],
                        IGNORE_MULTIPLE
                    ) : 0;
                    if ($byid) {
                        $out['values'][] = $byid;
                        if ($byid !== $bypath) {
                            $note('warn', 'transfer_r_dept_idnumber', categories::all()[$byid]->name);
                        }
                    } else if ($bypath) {
                        $out['values'][] = $bypath;
                        if ($idnumber !== '') {
                            $note('warn', 'transfer_r_dept_path', $label);
                        }
                    } else {
                        $missing[] = $label;
                        $note('bad', 'transfer_r_dept_missing', $label);
                    }
                }
                break;
            case 'catyear':
            case 'dateyear':
                $labels = [];
                foreach (years::all() as $year) {
                    $labels[\core_text::strtolower(trim($year->label))] = (int)$year->id;
                }
                foreach (is_array($node['years'] ?? null) ? $node['years'] : [] as $label) {
                    $key = \core_text::strtolower(trim((string)$label));
                    if ($key === conditions::CURRENT) {
                        $out['values'][] = conditions::CURRENT;
                    } else if (isset($labels[$key])) {
                        $out['values'][] = $labels[$key];
                    } else {
                        $missing[] = (string)$label;
                        $note('bad', 'transfer_r_year_missing', (string)$label);
                    }
                }
                break;
            case 'module':
                $code = trim((string)($node['module'] ?? ''));
                $id = $code === '' ? 0 : (int)$DB->get_field_select(
                    'course',
                    'id',
                    $DB->sql_equal('shortname', ':code', false),
                    ['code' => $code],
                    IGNORE_MULTIPLE
                );
                if ($id) {
                    $out['values'][] = $id;
                } else if ($code !== '') {
                    $missing[] = $code;
                    $note('bad', 'transfer_r_module_missing', $code);
                }
                break;
            default:
                $out['values'][] = (string)($node['text'] ?? '');
        }
        if ($missing && !$out['values']) {
            $out['missing'] = implode(', ', $missing);
        }
        return $out;
    }

    /**
     * The category at a path of names from the top, or 0.
     *
     * @param string $path "Faculty of Science / Biosciences"
     * @return int
     */
    protected static function category_by_path(string $path): int {
        if ($path === '') {
            return 0;
        }
        foreach (categories::all() as $cat) {
            if (self::category_path((int)$cat->id) === $path) {
                return (int)$cat->id;
            }
        }
        return 0;
    }
}
