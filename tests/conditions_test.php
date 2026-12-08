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

namespace block_le_hub_dashboard;

use block_le_dashboard\local\years;
use block_le_hub_dashboard\local\categories;
use block_le_hub_dashboard\local\conditions;
use block_le_hub_dashboard\local\editor;
use block_le_hub_dashboard\local\transfer;
use block_le_hub_dashboard\local\views;

/**
 * A view's conditions (N1 to N8): the tree's limits, the SQL and PHP forms agreeing for every type of line, each
 * negated and nested, the two year conditions, counts and samples, the sentence, and export and import.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_le_hub_dashboard\local\conditions
 * @covers     \block_le_hub_dashboard\local\categories
 * @covers     \block_le_hub_dashboard\local\editor
 * @covers     \block_le_hub_dashboard\local\transfer
 * @covers     \block_le_hub_dashboard\local\views
 */
final class conditions_test extends \advanced_testcase {
    /** @var \stdClass[] Courses by short name. */
    protected array $courses = [];

    /** @var \stdClass[] Categories by name. */
    protected array $cats = [];

    /** @var array[] Index rows: name => [cmid, course code]. */
    protected array $cms = [];

    /** @var int[] Academic year ids by label. */
    protected array $years = [];

    /** @var int The fixed time: 8 December 2026, in the academic year 2026/27. */
    protected int $now;

    /** @var int The user whose views are tested. */
    protected int $u;

    /**
     * Categories with two year folders, courses with and without dates, and assessments due in two years.
     */
    protected function fixtures(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->now = make_timestamp(2026, 12, 8);
        $DB->delete_records(years::TABLE);
        years::create_defaults($this->now);
        foreach (years::all() as $year) {
            $this->years[$year->label] = (int)$year->id;
        }
        set_config('defaultacademicyear', 0, 'block_le_dashboard');
        $make = function (string $name, ?string $parent = null, string $idnumber = '') use ($gen) {
            $this->cats[$name] = $gen->create_category(['name' => $name, 'idnumber' => $idnumber,
                'parent' => $parent ? $this->cats[$parent]->id : 0]);
        };
        $make('Science', null, 'SCI');
        $make('Biology', 'Science', 'BIO');
        $make('2025/6', 'Biology');
        $make('2026/27', 'Biology');
        $make('Arts');
        $make('History', 'Arts');
        // Code => [category, start, end]: only PHY1 and MTH2003 have dates.
        $where = [
            'BIO1-2526' => ['2025/6', 0, 0],
            'BIO1-2627' => ['2026/27', 0, 0],
            'PHY1' => ['Science', make_timestamp(2026, 9, 20), make_timestamp(2027, 6, 1)],
            'HIS1' => ['History', 0, 0],
            'MTH2003' => ['Arts', make_timestamp(2025, 9, 20), make_timestamp(2026, 6, 1)],
        ];
        foreach ($where as $code => [$cat, $start, $end]) {
            $this->courses[$code] = $gen->create_course(['shortname' => $code, 'category' => $this->cats[$cat]->id]);
            $DB->update_record('course', (object)['id' => $this->courses[$code]->id, 'startdate' => $start,
                'enddate' => $end]);
        }
        // Name => [course, due].
        $work = [
            'Lab A' => ['BIO1-2526', make_timestamp(2026, 1, 15)],
            'Lab B' => ['BIO1-2627', make_timestamp(2027, 1, 15)],
            'Problem set' => ['PHY1', null],
            'Essay this year' => ['HIS1', make_timestamp(2026, 11, 1)],
            'Essay last year' => ['HIS1', make_timestamp(2026, 3, 1)],
            'Sheet' => ['MTH2003', null],
        ];
        foreach ($work as $name => [$code, $due]) {
            $cmid = 900000 + count($this->cms);
            $DB->insert_record('block_le_dashboard_cm', (object)['cmid' => $cmid, 'courseid' => $this->courses[$code]->id,
                'modname' => 'assign', 'adapter' => 'assign', 'name' => $name, 'assesstype' => 'summative',
                'stages' => 'marked', 'due' => $due, 'latestdue' => $due]);
            $this->cms[$name] = [$cmid, $code];
        }
        categories::reset();
        $this->u = (int)$gen->create_user()->id;
    }

    #[\Override]
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/blocks/le_hub_dashboard/tests/generator/lib.php');
        parent::setUpBeforeClass();
    }

    /**
     * A view holding a tree, read back as views::all() gives it.
     *
     * @param array $tree
     * @return \stdClass
     */
    protected function view(array $tree): \stdClass {
        $id = views::create($this->u, 'Test');
        views::set_conditions($id, $this->u, $tree);
        return views::get($id, $this->u);
    }

    /**
     * A category's id.
     *
     * @param string $name
     * @return int
     */
    protected function cat(string $name): int {
        return (int)$this->cats[$name]->id;
    }

    /**
     * Which assessments the SQL form picks out, by name.
     *
     * @param \stdClass $view
     * @param int|null $now
     * @return string[]
     */
    protected function sql_picks(\stdClass $view, ?int $now = null): array {
        global $DB;
        [$sql, $params] = views::in_view_sql($view, 'c', $now ?? $this->now);
        $cmids = array_map('intval', $DB->get_fieldset_sql("SELECT c.cmid FROM {block_le_dashboard_cm} c WHERE $sql", $params));
        return array_keys(array_filter($this->cms, fn($cm) => in_array($cm[0], $cmids, true)));
    }

    /**
     * Which assessments the PHP form picks out, by name.
     *
     * @param \stdClass $view
     * @return string[]
     */
    protected function php_picks(\stdClass $view): array {
        global $DB;
        $out = [];
        foreach ($this->cms as $name => [$cmid, $code]) {
            $course = $this->courses[$code];
            $path = $DB->get_field('course_categories', 'path', ['id' => $course->category]);
            $row = $DB->get_record('block_le_dashboard_cm', ['cmid' => $cmid]);
            if (views::cm_in_view($view, $course, $path, $cmid, $row, $this->now)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * The SQL and PHP forms agree, and each type of line does what it says: on its own, negated, and nested in
     * "all" and "any".
     */
    public function test_sql_and_php_forms_agree(): void {
        $this->fixtures();
        $dept = fn(string ...$names) => ['type' => 'dept', 'values' => array_map([$this, 'cat'], $names)];
        $code = fn(string $type, string $text) => ['type' => $type, 'values' => [$text]];
        $module = fn(string $c) => ['type' => 'module', 'values' => [$c]];
        $year = fn(string $type, ...$values) => ['type' => $type, 'values' => array_map(
            fn($v) => $v === 'current' ? 'current' : $this->years[$v],
            $values
        )];
        $set = fn(string $op, array ...$items) => ['op' => $op, 'items' => $items];
        $not = fn(array $node) => ['not' => true] + $node;
        $all = array_keys($this->cms);
        $bio = ['Lab A', 'Lab B'];
        $his = ['Essay this year', 'Essay last year'];
        $cases = [
            'a department and everything under it' => [$set('any', $dept('Science')), ['Lab A', 'Lab B', 'Problem set']],
            'several departments in one line' => [$set('any', $dept('Biology', 'History')), array_merge($bio, $his)],
            'code starts with' => [$set('any', $code('starts', 'bio1')), $bio],
            'code contains, two words both match' => [$set('any', $code('contains', '2627 bio')), ['Lab B']],
            'a blank code line matches nothing' => [$set('any', $code('contains', '  ')), []],
            'a single module, by code' => [$set('any', $module('his1')), $his],
            'any adds lines up' => [$set('any', $dept('History'), $code('starts', 'PHY')),
                ['Problem set', 'Essay this year', 'Essay last year']],
            'all narrows' => [$set('all', $dept('Science'), $code('contains', '2526')), ['Lab A']],
            'must not takes away' => [$set('all', $dept('Science'), $not($code('contains', '2526'))),
                ['Lab B', 'Problem set']],
            'must not alone is everything else' => [$set('all', $not($dept('Science'))),
                ['Essay this year', 'Essay last year', 'Sheet']],
            'a set inside a set' => [$set(
                'any',
                $set('all', $dept('Biology'), $not($code('contains', '2627'))),
                $module('HIS1')
            ), ['Lab A', 'Essay this year', 'Essay last year']],
            'a negated set' => [$set('all', $not($set('any', $dept('Science'), $dept('History')))), ['Sheet']],
            'an empty set inside adds nothing' => [$set('any', $dept('History'), $set('all')), $his],
            'an empty set in an all takes nothing away' => [$set('all', $dept('History'), $set('any')), $his],
            'a negated empty set matches nothing either' => [$set('any', $not($set('any'))), []],
            'no lines match nothing' => [$set('any'), []],
            'a negated empty view matches nothing' => [$not($set('any')), []],
            'year by category: the folder, whatever the dates' => [$set('any', $year('catyear', '2025/26')), ['Lab A']],
            'year by category: current year' => [$set('any', $year('catyear', 'current')), ['Lab B']],
            'year by category: two years' => [$set('any', $year('catyear', '2025/26', '2026/27')), $bio],
            'year by dates: a deadline in the year, or the course dates' => [$set('any', $year('dateyear', '2026/27')),
                ['Lab B', 'Problem set', 'Essay this year']],
            'year by dates: assessment by assessment' => [$set('all', $dept('History'), $year('dateyear', '2025/26')),
                ['Essay last year']],
            'year by dates: current year, negated' => [$set('all', $not($year('dateyear', 'current'))),
                ['Lab A', 'Essay last year', 'Sheet']],
            'the two years can disagree' => [$set('all', $year('catyear', '2025/26'), $year('dateyear', '2026/27')), []],
            'the two years can agree' => [$set('all', $year('catyear', '2025/26'), $year('dateyear', '2025/26')), ['Lab A']],
            'a year the site lost matches nothing' => [$set('any', ['type' => 'dateyear', 'values' => [999999]]), []],
            'a department the site lost matches nothing' => [$set('any', ['type' => 'dept', 'values' => [999999]]), []],
        ];
        foreach ($cases as $label => [$tree, $expected]) {
            $view = $this->view($tree);
            $this->assertSame($expected, $this->sql_picks($view), "SQL: $label");
            $this->assertSame($expected, $this->php_picks($view), "PHP: $label");
        }
        $this->assertCount(6, $all);
    }

    /**
     * A view without a "Year (by dates)" line keeps the id-list form (L6); one with it is asked row by row (N3).
     */
    public function test_the_sql_form_follows_what_the_view_asks(): void {
        $this->fixtures();
        [$sql] = views::in_view_sql($this->view(['items' => [['type' => 'dept', 'values' => [$this->cat('Science')]]]]));
        $this->assertStringContainsString('c.courseid IN (SELECT co.id', $sql);
        $this->assertStringContainsString('co.category IN', $sql);
        $this->assertStringNotContainsStringIgnoringCase('like', $sql);
        [$sql] = views::in_view_sql($this->view(['items' => [['type' => 'dateyear', 'values' => ['current']]]]));
        $this->assertStringContainsString('EXISTS (SELECT 1 FROM {course} co WHERE co.id = c.courseid', $sql);
    }

    /**
     * "Current year" moves on by itself (N5), for both year lines.
     */
    public function test_current_year_moves_on(): void {
        $this->fixtures();
        $later = make_timestamp(2027, 10, 1);
        $folder = $this->view(['items' => [['type' => 'catyear', 'values' => ['current']]]]);
        $this->assertSame(['Lab B'], $this->sql_picks($folder));
        $this->assertSame([], $this->sql_picks($folder, $later), 'no folder is named for 2027/28');
        $this->assertSame(['Lab A'], $this->sql_picks($folder, make_timestamp(2026, 3, 1)));
        $dates = $this->view(['items' => [['type' => 'dateyear', 'values' => ['current']]]]);
        $this->assertSame(['Lab A', 'Essay last year', 'Sheet'], $this->sql_picks($dates, make_timestamp(2026, 3, 1)));
    }

    /**
     * Which categories are year folders (N4): the year's label, or YYYY/Y and its spellings with the starting year.
     */
    public function test_year_folders(): void {
        $this->fixtures();
        $gen = $this->getDataGenerator();
        $extra = [];
        foreach (['2025-26', '2025 / 2026', '2025/26 resits', 'Year 2025/6', '1999/0'] as $name) {
            $extra[$name] = (int)$gen->create_category(['name' => $name])->id;
        }
        categories::reset();
        $folders = categories::year_categories();
        $this->assertEqualsCanonicalizing(
            [$this->cat('2025/6'), $extra['2025-26'], $extra['2025 / 2026']],
            $folders[$this->years['2025/26']]
        );
        $this->assertSame([$this->cat('2026/27')], $folders[$this->years['2026/27']]);
        $this->assertCount(2, $folders, 'a name that only holds a year, or a year not in the list, is no folder');
    }

    /**
     * What is saved (N1): the limits, the minimal cover, names trimmed, unknown things refused.
     */
    public function test_normalise(): void {
        $this->fixtures();
        $tree = conditions::normalise(['op' => 'nonsense', 'name' => '  Mine  ', 'items' => [
            ['type' => 'dept', 'values' => [$this->cat('Biology'), $this->cat('Science'), 0, 'x'], 'not' => 1,
                'name' => str_repeat('n', 150)],
            ['type' => 'catyear', 'values' => ['current', (string)$this->years['2025/26'], 0, 'current']],
            ['type' => 'starts', 'values' => ['  MTH  ', 'ignored']],
            ['type' => 'module', 'values' => ['phy1']],
            ['type' => 'contains', 'values' => []],
            'not a node',
        ]]);
        $this->assertSame('any', $tree['op']);
        $this->assertSame('Mine', $tree['name']);
        $this->assertSame([$this->cat('Science')], $tree['items'][0]['values'], 'the minimal cover (C3)');
        $this->assertTrue($tree['items'][0]['not']);
        $this->assertSame(100, \core_text::strlen($tree['items'][0]['name']));
        $this->assertSame(['current', $this->years['2025/26']], $tree['items'][1]['values']);
        $this->assertSame(['MTH'], $tree['items'][2]['values']);
        $this->assertSame([(int)$this->courses['PHY1']->id], $tree['items'][3]['values']);
        $this->assertSame([], $tree['items'][4]['values']);
        $this->assertCount(5, $tree['items']);
        $this->assertSame(5, conditions::lines($tree));
        $this->assertSame($tree['items'][3], conditions::at($tree, '3'));
        $this->assertNull(conditions::at($tree, '3.0'));
        $this->assertSame(conditions::blank(), conditions::decode('not json'));

        $deep = ['items' => [['items' => [['items' => [['items' => []]]]]]]];
        $this->assertSame(1, count(conditions::normalise($deep)['items']), 'four levels are allowed');
        foreach (
            [
                'a fifth level' => ['items' => [['items' => [['items' => [['items' => [['items' => []]]]]]]]]],
                'a fifty-first line' => ['items' => array_fill(0, 51, ['type' => 'starts', 'values' => ['A']])],
                'an unknown type' => ['items' => [['type' => 'sql', 'values' => ['1=1']]]],
                'a module code nobody has' => ['items' => [['type' => 'module', 'values' => ['NOPE']]]],
                'a line where the set should be' => ['type' => 'starts', 'values' => ['A']],
            ] as $label => $bad
        ) {
            try {
                conditions::normalise($bad);
                $this->fail("Not refused: $label");
            } catch (\moodle_exception $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    /**
     * Counts are in modules (N7): a line counts a module when it, or one of its assessments, matches; the hub's
     * categories bound the count; the sample lists codes in order.
     */
    public function test_counts_and_samples(): void {
        $this->fixtures();
        $count = fn(array $node, int $sample = 0) => views::node_sample(
            conditions::normalise(['items' => [$node]])['items'][0],
            $this->now,
            $sample
        );
        $this->assertSame([3, ['BIO1-2526', 'BIO1-2627']], $count(['type' => 'dept', 'values' => [$this->cat('Science')]], 2));
        $this->assertSame([3, ['BIO1-2627', 'HIS1', 'PHY1']], $count(['type' => 'dateyear', 'values' => ['current']], 6));
        $this->assertSame([2, []], $count(['type' => 'dateyear', 'values' => ['current'], 'not' => true]));
        $this->assertSame([0, []], $count(['type' => 'starts', 'values' => ['ZZZ']], 6));
        $view = $this->view(['items' => [['type' => 'dateyear', 'values' => [$this->years['2025/26']]]]]);
        $this->assertSame([3, 5], views::module_counts($view, $this->now));

        set_config('categories', $this->cat('Arts'), 'block_le_hub_dashboard');
        categories::reset();
        $this->assertSame([1, ['HIS1']], $count(['type' => 'dateyear', 'values' => ['current']], 6));
        $this->assertSame([2, ['HIS1', 'MTH2003']], $count(['type' => 'dept', 'values' => [$this->cat('Science')],
            'not' => true], 6), 'must not never reaches outside the hub');
    }

    /**
     * The sentence a view reads as (N6): names stand for their lines, and the full logic is still there.
     */
    public function test_sentence_and_names(): void {
        $this->fixtures();
        $this->assertSame('Nothing yet: add a condition to show modules.', (new editor(
            $this->view(['items' => []]),
            $this->now
        ))->sentence(true));
        $view = $this->view(['op' => 'any', 'items' => [
            ['op' => 'all', 'name' => 'Biology, not this year', 'items' => [
                ['type' => 'dept', 'values' => [$this->cat('Biology'), $this->cat('History')]],
                ['type' => 'catyear', 'values' => ['current'], 'not' => true],
            ]],
            ['type' => 'starts', 'values' => ['HIS'], 'name' => 'History cover', 'not' => true],
            ['type' => 'module', 'values' => ['PHY1']],
            ['type' => 'contains', 'values' => []],
        ]]);
        $editor = new editor($view, $this->now);
        $this->assertSame('Modules “Biology, not this year” or not “History cover” or is PHY1.', $editor->sentence(true));
        $this->assertSame('Modules (in Biology or History and not in the Current year (2026/27) folder) or '
            . 'not code starts HIS or is PHY1.', $editor->sentence(false));
        $context = $editor->export();
        $this->assertTrue($context['hasnames']);
        $this->assertTrue($context['hasyear']);
        $this->assertSame('5 of 5 modules', $context['modules']);
        $set = $context['root']['items'][0];
        $this->assertSame('Biology, not this year', $set['lead']);
        $this->assertSame('0.1', $set['items'][1]['path']);
        $this->assertSame('2 match', $set['count']);
        $this->assertSame('3 match', $set['items'][0]['count']);
        $this->assertSame('Biology, History', $set['items'][0]['wording']);
        $this->assertTrue($context['root']['items'][3]['zero']);
        $this->assertFalse($context['root']['canaddset'] && !$set['canaddset']);
    }

    /**
     * A view exported and imported again holds the same assessments and names (N8); only the user's own views
     * are exported; ignored assessments stay behind.
     */
    public function test_export_and_import_round_trip(): void {
        $this->fixtures();
        $view = $this->view(['op' => 'all', 'items' => [
            ['type' => 'dept', 'values' => [$this->cat('Science')], 'name' => 'Science faculty'],
            ['op' => 'any', 'not' => true, 'name' => 'Old or resit', 'items' => [
                ['type' => 'catyear', 'values' => [$this->years['2025/26']]],
                ['type' => 'contains', 'values' => ['resit']],
            ]],
            ['type' => 'dateyear', 'values' => ['current']],
            ['type' => 'module', 'values' => ['PHY1'], 'not' => true],
        ]]);
        views::set_alloc_days((int)$view->id, $this->u, 21);
        views::add_exception((int)$view->id, $this->u, 'outcm', $this->cms['Lab B'][0]);
        $view = views::get((int)$view->id, $this->u);
        $file = transfer::export($view);
        $this->assertSame(transfer::FORMAT, $file['format']);
        $this->assertSame(['idnumber' => 'SCI', 'path' => 'Science'], $file['conditions']['of'][0]['departments'][0]);
        $this->assertSame(['2025/26'], $file['conditions']['of'][1]['of'][0]['years']);
        $this->assertSame('PHY1', $file['conditions']['of'][3]['module']);
        $this->assertStringNotContainsString((string)$this->cms['Lab B'][0], json_encode($file));

        $read = transfer::read(json_encode($file), $this->u);
        $this->assertTrue($read['ok']);
        $this->assertSame('Test (2)', $read['views'][0]['name']);
        $this->assertStringContainsString('comes in as a new view', $read['report'][0]['text']);
        $this->assertSame('Lines: 5. Sets: 2. Their names come with them.', $read['report'][1]['text']);
        $this->assertCount(2, $read['report'], 'everything was found where the file said');
        $copy = views::get(transfer::save($read['views'], $this->u), $this->u);
        $this->assertSame($view->tree, $copy->tree);
        $this->assertSame(21, (int)$copy->allocdays);
        $this->assertSame([], $copy->outcm);

        $other = (int)$this->getDataGenerator()->create_user()->id;
        views::create($other, 'Private');
        $all = transfer::export_all($this->u);
        $this->assertSame(['Test', 'Test (2)'], array_column($all['views'], 'name'));
        $read = transfer::read(json_encode($all), $other);
        $this->assertSame(['Test', 'Test (2)'], array_column($read['views'], 'name'));
    }

    /**
     * What an import finds (N8): a department by its ID number though it moved, by its path when it has no ID
     * number, or not at all; a year or a module the site lacks; a file that is not a view.
     */
    public function test_import_matches_and_reports(): void {
        $this->fixtures();
        $file = fn(array $of) => json_encode(['format' => transfer::FORMAT, 'version' => 1, 'name' => 'In',
            'conditions' => ['must' => 'must', 'match' => 'any', 'of' => $of]]);
        $read = transfer::read($file([
            ['type' => 'dept', 'must' => 'must', 'departments' => [['idnumber' => 'BIO', 'path' => 'Elsewhere / Biology']]],
            ['type' => 'dept', 'must' => 'must not', 'departments' => [['idnumber' => 'HISTORY', 'path' => 'Arts / History']]],
            ['type' => 'dept', 'must' => 'must', 'name' => 'Sport', 'departments' => [['idnumber' => 'SPO',
                'path' => 'Science / Centre for Sport']]],
            ['type' => 'dateyear', 'must' => 'must', 'years' => ['current', '1999/00']],
            ['type' => 'catyear', 'must' => 'must', 'years' => ['1999/00']],
            ['type' => 'module', 'must' => 'must', 'module' => 'NOPE1'],
            ['type' => 'starts', 'must' => 'must', 'text' => 'MTH'],
        ]), $this->u);
        $this->assertTrue($read['ok']);
        $texts = array_column($read['report'], 'text');
        $this->assertContains('Biology: found by its ID number.', $texts);
        $this->assertContains('History: found by its path.', $texts);
        $this->assertContains('Centre for Sport: not found. The line matches nothing until you pick a department.', $texts);
        $this->assertContains('Module NOPE1: not found. The line matches nothing.', $texts);
        $lines = $read['views'][0]['tree']['items'];
        $this->assertSame([$this->cat('Biology')], $lines[0]['values']);
        $this->assertSame([$this->cat('History')], $lines[1]['values']);
        $this->assertTrue($lines[1]['not']);
        $this->assertSame('Centre for Sport', $lines[2]['missing']);
        $this->assertSame('Sport', $lines[2]['name']);
        $this->assertSame(['current'], $lines[3]['values']);
        $this->assertArrayNotHasKey('missing', $lines[3], 'a line with something found keeps what it found');
        $this->assertSame('1999/00', $lines[4]['missing']);
        $this->assertSame('NOPE1', $lines[5]['missing']);
        $view = views::get(transfer::save($read['views'], $this->u), $this->u);
        $this->assertSame([0, []], views::node_sample($view->tree['items'][2], $this->now, 6));
        $context = (new editor($view, $this->now))->export();
        $this->assertSame('Not found: Centre for Sport', $context['root']['items'][2]['wording']);

        foreach (
            [
                'not JSON' => 'hello',
                'another format' => json_encode(['format' => 'something/else', 'conditions' => ['of' => []]]),
                'no conditions' => json_encode(['format' => transfer::FORMAT, 'name' => 'x']),
                'a line where the set should be' => json_encode(['format' => transfer::FORMAT,
                    'conditions' => ['type' => 'starts', 'text' => 'A']]),
                'an empty list' => json_encode(['format' => transfer::FORMAT_LIST, 'views' => []]),
            ] as $label => $bad
        ) {
            $read = transfer::read($bad, $this->u);
            $this->assertFalse($read['ok'], $label);
            $this->assertSame('This file is not a Hub dashboard view.', $read['report'][0]['text'], $label);
        }
        $this->assertFalse(transfer::read(str_repeat(' ', transfer::MAX_BYTES + 1), $this->u)['ok']);
        $toodeep = ['format' => transfer::FORMAT, 'conditions' => ['of' => [['of' => [['of' => [['of' => [['of' => []]]]]]]]]]];
        $read = transfer::read(json_encode($toodeep), $this->u);
        $this->assertFalse($read['ok']);
        $this->assertStringContainsString('4 levels', $read['report'][0]['text']);
    }

    /**
     * Copying a view copies its conditions, their names and its exceptions (scope default l).
     */
    public function test_copy_carries_conditions_names_and_exceptions(): void {
        $this->fixtures();
        $view = $this->view(['items' => [['type' => 'starts', 'values' => ['HIS'], 'name' => 'History cover']]]);
        views::add_exception((int)$view->id, $this->u, 'outcm', $this->cms['Essay last year'][0]);
        $copy = views::get(views::create($this->u, 'Copy', (int)$view->id), $this->u);
        $this->assertSame('History cover', $copy->tree['items'][0]['name']);
        $this->assertSame(['Essay this year'], $this->sql_picks($copy));
        $this->assertSame(conditions::blank(), views::get(views::create($this->u, 'New'), $this->u)->tree);
    }
}
