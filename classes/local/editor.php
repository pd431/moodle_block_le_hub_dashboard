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
 * What the view editor shows (P7, N9): a view's conditions as nested sets and lines with their wording, names
 * (N6) and counts (N7), the sentence the view reads as, its exceptions and its window. What the conditions match
 * is local/conditions' business; this class only words and lays out.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class editor {
    /** The component, for strings. */
    const C = 'block_le_hub_dashboard';

    /** @var int */
    protected int $now;
    /** @var \stdClass[] Every category, by id. */
    protected array $cats;
    /** @var \stdClass[] Every academic year, by id. */
    protected array $years;
    /** @var string[] Course codes by id, for the single modules the tree names. */
    protected array $codes;
    /** @var int[] The single modules that sit outside the hub's categories (C1). */
    protected array $outside;

    /**
     * Constructor.
     *
     * @param \stdClass $view As views::all() returns.
     * @param int $now
     */
    public function __construct(
        /** @var \stdClass The view. */
        protected \stdClass $view,
        int $now
    ) {
        $this->now = $now;
        $this->cats = categories::all();
        $this->years = years::all();
        $this->codes = views::course_codes(array_merge(self::modules($view->tree), $view->outcourse));
        $this->outside = self::outside_courses(self::modules($view->tree));
    }

    /**
     * The course ids a tree's single-module lines name.
     *
     * @param array $node
     * @return int[]
     */
    protected static function modules(array $node): array {
        if (!conditions::is_set($node)) {
            return $node['type'] === 'module' ? array_map('intval', $node['values']) : [];
        }
        return array_merge([], ...array_map([self::class, 'modules'], $node['items']));
    }

    /**
     * Which of some courses sit outside the categories the hub works in (C1): a view keeps a module it names, but
     * its rows are not shown and the editor says so.
     *
     * @param int[] $courseids
     * @return int[]
     */
    protected static function outside_courses(array $courseids): array {
        global $DB;
        if (!$courseids || categories::valid() === null) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $courseids), SQL_PARAMS_NAMED);
        $out = [];
        foreach ($DB->get_records_select_menu('course', "id $insql", $params, '', 'id, category') as $id => $category) {
            if (!categories::inside((int)$category)) {
                $out[] = (int)$id;
            }
        }
        return $out;
    }

    /**
     * The editor's template context.
     *
     * @return array
     */
    public function export(): array {
        $view = $this->view;
        $categories = views::categories();
        foreach ($categories as &$cat) {
            $cat['checked'] = false;
        }
        unset($cat);
        $out = array_map(fn($id) => ['id' => (int)$id, 'code' => $this->codes[$id] ?? (string)$id], $view->outcourse);
        [$in, $total] = views::module_counts($view, $this->now);
        $sentence = $this->sentence(true);
        $full = $this->sentence(false);
        return [
            'tree' => json_encode($view->tree),
            'root' => $this->node($view->tree, '', 1),
            'sentence' => $sentence,
            'sentencefull' => $full,
            'hasnames' => $sentence !== $full,
            'hasyear' => conditions::has_type($view->tree, conditions::YEARS),
            'picker' => [
                'id' => \html_writer::random_id('hubcats'),
                'label' => get_string('editor_departments', self::C),
                'categories' => $categories,
                'hascategories' => !empty($categories),
            ],
            'outcourses' => $out, 'hasoutcourses' => !empty($out),
            'outcms' => $this->outcms(), 'hasoutcms' => !empty($view->outcm),
            'hasexceptions' => !empty($out) || !empty($view->outcm),
            'allocdays' => (int)$view->allocdays,
            'modules' => get_string('modules_count', self::C, ['in' => $in, 'total' => $total]),
        ];
    }

    /**
     * The assessments ignored from a row, by name.
     *
     * @return array[]
     */
    protected function outcms(): array {
        global $DB;
        if (!$this->view->outcm) {
            return [];
        }
        $out = [];
        [$insql, $params] = $DB->get_in_or_equal($this->view->outcm, SQL_PARAMS_NAMED);
        foreach ($DB->get_records_select('block_le_dashboard_cm', "cmid $insql", $params, 'name', 'cmid, name, courseid') as $cm) {
            $out[] = ['id' => (int)$cm->cmid, 'name' => format_string(
                $cm->name,
                true,
                ['context' => \context_course::instance($cm->courseid), 'escape' => false]
            )];
        }
        return $out;
    }

    /**
     * One node as the template takes it. Every key is set on every node, so a nested node never reads its
     * parent's value.
     *
     * @param array $node
     * @param string $path "" for the tree, "0.2" for the third item of its first item.
     * @param int $depth The depth of the set this node is, or sits in.
     * @return array
     */
    protected function node(array $node, string $path, int $depth): array {
        $isset = conditions::is_set($node);
        $isroot = $path === '';
        [$count] = $isroot ? [0] : views::node_sample($node, $this->now);
        $type = $isset ? '' : $node['type'];
        $isyear = in_array($type, conditions::YEARS, true);
        $iscode = $type === 'starts' || $type === 'contains';
        $wording = $isset ? '' : $this->wording($node);
        $name = (string)($node['name'] ?? '');
        $kind = $isset ? get_string('cond_set', self::C) : get_string('cond_' . $type, self::C);
        $items = [];
        foreach ($isset ? $node['items'] : [] as $i => $item) {
            $items[] = $this->node($item, $isroot ? (string)$i : "$path.$i", $depth + (conditions::is_set($item) ? 1 : 0));
        }
        // What the line is called in labels: its name, else its type and wording ("Department Biosciences"), or
        // only the wording when that already says what is wrong ("Not found: Centre for Sport").
        $title = $name !== '' ? $name : ($isset ? $kind : (empty($node['missing']) ? trim("$kind $wording") : $wording));
        return [
            'path' => $path,
            'isset' => $isset,
            'isline' => !$isset,
            'isroot' => $isroot,
            'nested' => $isset && !$isroot,
            'name' => $name,
            'hasname' => $name !== '',
            'title' => $isroot ? get_string('cond_root', self::C) : $title,
            'lead' => $isroot ? get_string('cond_root', self::C) : ($name !== '' ? $name : $kind),
            'not' => !empty($node['not']),
            'opall' => $isset && $node['op'] === 'all',
            'kind' => $kind,
            'type' => $type,
            'isdept' => $type === 'dept',
            'isyear' => $isyear,
            'iscode' => $iscode,
            'ismodule' => $type === 'module',
            'hasinput' => $iscode || $type === 'module',
            'value' => $iscode ? (string)($node['values'][0] ?? '') : ($type === 'module' ? $wording : ''),
            'wording' => $wording,
            'missing' => !$isset && !empty($node['missing']),
            'outside' => $type === 'module' && $node['values'] && in_array((int)$node['values'][0], $this->outside, true)
                ? get_string('editor_outside', self::C, $wording) : '',
            'yearoptions' => $isyear ? $this->year_options($node['values']) : [],
            'deptids' => $type === 'dept' ? implode(',', $node['values']) : '',
            'count' => get_string('cond_count', self::C, $count),
            'zero' => !$isroot && $count === 0,
            'hascount' => !$isroot,
            'items' => $items,
            'hasitems' => !empty($items),
            'canaddset' => $isset && $depth < conditions::MAX_DEPTH,
            'types' => $isset ? array_map(
                fn($t) => ['type' => $t, 'label' => get_string('cond_' . $t, self::C)],
                conditions::TYPES
            ) : [],
        ];
    }

    /**
     * The year checkboxes of a year line: "Current year" first, then every year, newest first.
     *
     * @param array $values
     * @return array[]
     */
    protected function year_options(array $values): array {
        $options = [[
            'value' => conditions::CURRENT,
            'label' => $this->year_label(conditions::CURRENT),
            'checked' => in_array(conditions::CURRENT, $values, true),
        ]];
        foreach (array_reverse($this->years, true) as $year) {
            $options[] = ['value' => (int)$year->id, 'label' => $this->year_label((int)$year->id),
                'checked' => in_array((int)$year->id, $values, true)];
        }
        return $options;
    }

    /**
     * A year value's label: the year's own, or "Current year (2026/27)".
     *
     * @param int|string $value
     * @return string
     */
    protected function year_label($value): string {
        if ($value === conditions::CURRENT) {
            $current = $this->years[years::default_id($this->now)] ?? null;
            return $current
                ? get_string('cond_currentyear_is', self::C, format_string($current->label, true, ['escape' => false]))
                : get_string('cond_currentyear', self::C);
        }
        return isset($this->years[$value])
            ? format_string($this->years[$value]->label, true, ['escape' => false])
            : get_string('cond_goneyear', self::C);
    }

    /**
     * What a line holds, in words: its departments, years, code text or module code.
     *
     * @param array $line
     * @param string $glue Between several values.
     * @return string
     */
    protected function wording(array $line, string $glue = ', '): string {
        if (!empty($line['missing'])) {
            return get_string('cond_missing', self::C, $line['missing']);
        }
        $values = $line['values'];
        switch ($line['type']) {
            case 'dept':
                $names = array_map(fn($id) => isset($this->cats[$id])
                    ? format_string($this->cats[$id]->name, true, ['escape' => false])
                    : get_string('cond_gonedept', self::C), $values);
                return implode($glue, $names);
            case 'catyear':
            case 'dateyear':
                return implode($glue, array_map([$this, 'year_label'], $values));
            case 'module':
                return $values ? ($this->codes[(int)$values[0]] ?? (string)$values[0]) : '';
            default:
                return (string)($values[0] ?? '');
        }
    }

    /**
     * The view in one sentence: "Modules in Biosciences or code starts HIS." A named line or set reads as its
     * name when names are asked for (N6).
     *
     * @param bool $names
     * @return string
     */
    public function sentence(bool $names): string {
        $text = $this->phrase($this->view->tree, $names, true);
        return $text === null ? get_string('sentence_empty', self::C) : get_string('sentence', self::C, $text);
    }

    /**
     * One node's part of the sentence; null for an empty set or a line with nothing in it.
     *
     * @param array $node
     * @param bool $names
     * @param bool $top Whether the node is the tree itself.
     * @return string|null
     */
    protected function phrase(array $node, bool $names, bool $top = false): ?string {
        $not = !empty($node['not']);
        if ($names && !$top && ($node['name'] ?? '') !== '') {
            $text = get_string('sentence_named', self::C, $node['name']);
            return $not ? get_string('sentence_not', self::C, $text) : $text;
        }
        if (conditions::is_set($node)) {
            $parts = array_values(array_filter(
                array_map(fn($item) => $this->phrase($item, $names), $node['items']),
                fn($part) => $part !== null
            ));
            if (!$parts) {
                return null;
            }
            $text = implode(' ' . get_string($node['op'] === 'all' ? 'sentence_and' : 'sentence_or', self::C) . ' ', $parts);
            if (count($parts) > 1 && (!$top || $not)) {
                $text = "($text)";
            }
        } else {
            $wording = $this->wording($node, ' ' . get_string('sentence_or', self::C) . ' ');
            if ($wording === '') {
                return null;
            }
            $text = get_string('sentence_' . $node['type'], self::C, $wording);
        }
        return $not ? get_string('sentence_not', self::C, $text) : $text;
    }
}
