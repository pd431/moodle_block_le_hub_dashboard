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

use block_le_hub_dashboard\external\add_note;
use block_le_hub_dashboard\external\export_views;
use block_le_hub_dashboard\external\find;
use block_le_hub_dashboard\external\get_rows;
use block_le_hub_dashboard\external\get_view;
use block_le_hub_dashboard\external\ignore;
use block_le_hub_dashboard\external\import_view;
use block_le_hub_dashboard\external\refresh;
use block_le_hub_dashboard\external\sample;
use block_le_hub_dashboard\external\save_view;
use block_le_hub_dashboard\local\notes;
use block_le_hub_dashboard\local\views;
use core_external\external_api;

/**
 * The web services the page calls: each one needs hub access, does what it says, and hands back the rendered view
 * with its state.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_le_hub_dashboard\external\base
 * @covers     \block_le_hub_dashboard\external\get_view
 * @covers     \block_le_hub_dashboard\external\get_rows
 * @covers     \block_le_hub_dashboard\external\refresh
 * @covers     \block_le_hub_dashboard\external\save_view
 * @covers     \block_le_hub_dashboard\external\ignore
 * @covers     \block_le_hub_dashboard\external\add_note
 * @covers     \block_le_hub_dashboard\external\find
 * @covers     \block_le_hub_dashboard\external\sample
 * @covers     \block_le_hub_dashboard\external\export_views
 * @covers     \block_le_hub_dashboard\external\import_view
 * @covers     \block_le_hub_dashboard\observer
 */
final class external_test extends \advanced_testcase {
    /** @var \block_le_hub_dashboard_generator */
    protected $gen;

    /**
     * The hub fixtures, one assessment in MTH2003 and hub1 logged in with a view of the Faculty of Science.
     */
    protected function hub(): void {
        $this->resetAfterTest();
        // Index writers observe events after commit, so no test transaction (as My assessments' tests run).
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->gen = $this->getDataGenerator()->get_plugin_generator('block_le_hub_dashboard');
        \block_le_dashboard\fixture\steps::reset();
        $this->gen->hub_fixtures();
        $this->gen->assessment_with_marking_due(
            'summative',
            'assign',
            'Problem sheet 4',
            'MTH2003',
            '',
            '20 days ago',
            '2 days ago'
        );
        $this->gen->picked_categories('hub1', 'Faculty of Science');
        \block_le_dashboard\fixture\steps::instance()->catch_up();
        $this->setUser(\block_le_dashboard\fixture\steps::userid('hub1'));
    }

    /**
     * A reply: the view's HTML and the state it shows, decoded.
     *
     * @param array $reply
     * @return array [html, state]
     */
    protected static function reply(array $reply): array {
        return [$reply['html'], json_decode($reply['state'], true)];
    }

    /**
     * The view renders with its state; a person's search narrows it; the type is remembered.
     */
    public function test_get_view(): void {
        $this->hub();
        [$html, $state] = self::reply(external_api::clean_returnvalue(get_view::execute_returns(), get_view::execute()));
        $this->assertStringContainsString('Problem sheet 4', $html);
        $this->assertSame('summative', $state['type']);
        $this->assertSame((int)views::current((int)$this->user()->id)->id, $state['viewid']);

        $marker = \block_le_dashboard\fixture\steps::userid('marker1');
        [$html, $state] = self::reply(external_api::clean_returnvalue(
            get_view::execute_returns(),
            get_view::execute(-1, -1, 'both', $marker)
        ));
        $this->assertSame($marker, $state['personid']);
        $this->assertSame('both', $state['type']);
        $this->assertStringContainsString('Mo Marker', $html);
    }

    /**
     * Refresh re-reads what is on screen and answers with the view.
     */
    public function test_refresh(): void {
        $this->hub();
        [$html] = self::reply(external_api::clean_returnvalue(refresh::execute_returns(), refresh::execute()));
        $this->assertStringContainsString('Problem sheet 4', $html);
    }

    /**
     * Views: create, shape, allocation window, copy, rename, delete, each answering with the view now open.
     */
    public function test_save_view(): void {
        global $DB;
        $this->hub();
        $userid = (int)$this->user()->id;
        $mth = $DB->get_field('course', 'id', ['shortname' => 'MTH2003']);
        $arts = $DB->get_field('course_categories', 'id', ['idnumber' => 'ART']);

        [, $state] = self::reply(external_api::clean_returnvalue(
            save_view::execute_returns(),
            save_view::execute('create', 0, 'Arts team')
        ));
        $artsid = $state['viewid'];
        $this->assertSame('Arts team', views::get($artsid, $userid)->name);

        save_view::execute('conditions', $artsid, '', json_encode($this->gen::lines(['cat' => [$arts], 'starts' => ['MTH2'],
            'course' => ['his1']])));
        $lines = views::get($artsid, $userid)->tree['items'];
        $this->assertSame([(int)$arts], $lines[0]['values']);
        $this->assertSame(['MTH2'], $lines[1]['values']);
        $this->assertSame([(int)$DB->get_field('course', 'id', ['shortname' => 'HIS1'])], $lines[2]['values']);

        save_view::execute('allocdays', $artsid, '', '', 14);
        $this->assertSame(14, (int)views::get($artsid, $userid)->allocdays);

        [, $state] = self::reply(external_api::clean_returnvalue(
            save_view::execute_returns(),
            save_view::execute('copy', $artsid, 'Arts team (copy)')
        ));
        $this->assertNotSame($artsid, $state['viewid']);
        $this->assertSame(['MTH2'], views::get($state['viewid'], $userid)->tree['items'][1]['values']);

        save_view::execute('rename', $state['viewid'], 'Humanities');
        $this->assertSame('Humanities', views::get($state['viewid'], $userid)->name);

        [, $after] = self::reply(external_api::clean_returnvalue(
            save_view::execute_returns(),
            save_view::execute('delete', $state['viewid'])
        ));
        $this->assertNull(views::get($state['viewid'], $userid));
        $this->assertNotSame($state['viewid'], $after['viewid']);

        $this->expectException(\moodle_exception::class);
        save_view::execute('conditions', $artsid, '', json_encode($this->gen::lines(['course' => ['NOPE']])));
    }

    /**
     * Ignore takes an assessment or a module out of the view open; undo puts it back.
     */
    public function test_ignore_and_undo(): void {
        $this->hub();
        $userid = (int)$this->user()->id;
        $cmid = (int)\block_le_dashboard\fixture\steps::instance()->cm('Problem sheet 4')->id;
        [$html] = self::reply(external_api::clean_returnvalue(ignore::execute_returns(), ignore::execute('outcm', $cmid)));
        $this->assertStringNotContainsString('hub-row-name">Problem sheet 4', $html);
        $this->assertSame([$cmid], views::current($userid)->outcm);
        [$html] = self::reply(external_api::clean_returnvalue(ignore::execute_returns(), ignore::execute('outcm', $cmid, true)));
        $this->assertStringContainsString('Problem sheet 4', $html);
        $this->assertSame([], views::current($userid)->outcm);
    }

    /**
     * A note is kept against the assessment, and goes with it when the activity is deleted.
     */
    public function test_add_note(): void {
        $this->hub();
        $cm = \block_le_dashboard\fixture\steps::instance()->cm('Problem sheet 4');
        [$html] = self::reply(external_api::clean_returnvalue(
            add_note::execute_returns(),
            add_note::execute((int)$cm->id, 'Mo off sick', true)
        ));
        $this->assertStringContainsString('Mo off sick', $html);
        $notes = notes::for_cms([(int)$cm->id])[(int)$cm->id];
        $this->assertCount(1, $notes);
        $this->assertTrue($notes[0]['escalated']);
        $this->assertSame('Hana Hub', $notes[0]['author']);

        course_delete_module($cm->id);
        $this->assertSame([], notes::for_cms([(int)$cm->id]));

        $this->expectException(\invalid_parameter_exception::class);
        add_note::execute(999999, 'Nowhere');
    }

    /**
     * Find names staff and students the index knows, from two letters on.
     */
    public function test_find(): void {
        $this->hub();
        \block_le_dashboard\fixture\steps::instance()->have_submitted('student1', 'student2', 'Problem sheet 4');
        $this->gen->marked('student1', 'Problem sheet 4');
        \block_le_dashboard\fixture\steps::instance()->catch_up();
        $found = external_api::clean_returnvalue(find::execute_returns(), find::execute('m'));
        $this->assertSame(['staff' => [], 'students' => []], $found);
        $found = external_api::clean_returnvalue(find::execute_returns(), find::execute('Mo'));
        $this->assertSame(['Mo Marker'], array_column($found['staff'], 'name'));
        $found = external_api::clean_returnvalue(find::execute_returns(), find::execute('stud'));
        $this->assertSame(['Sam Student', 'Sue Student'], array_column($found['students'], 'name'));
        $this->assertSame([], $found['staff']);
    }


    /**
     * The frame comes without its rows or editor; get_rows renders the rows asked for, and the editor comes only when
     * asked for (L1, L2, L4).
     */
    public function test_get_rows_and_lazy_editor(): void {
        $this->hub();
        $cmid = (int)\block_le_dashboard\fixture\steps::instance()->cm('Problem sheet 4')->id;

        $reply = external_api::clean_returnvalue(get_view::execute_returns(), get_view::execute());
        $this->assertSame('', $reply['editor'] ?? '');
        $this->assertStringNotContainsString('hub-tree', $reply['html']);

        $reply = external_api::clean_returnvalue(get_view::execute_returns(), get_view::execute(-1, -1, '', 0, true));
        $this->assertStringContainsString('hub-tree', $reply['editor']);
        $this->assertStringContainsString('Faculty of Science', $reply['editor']);

        $rows = external_api::clean_returnvalue(get_rows::execute_returns(), get_rows::execute([$cmid]));
        $this->assertSame(1, $rows['count']);
        $this->assertStringContainsString('Problem sheet 4', $rows['html']);
        $this->assertMatchesRegularExpression('~data-group="(ready|chase|progress|done)"~', $rows['html']);

        // A cmid outside the view is not rendered.
        $rows = external_api::clean_returnvalue(get_rows::execute_returns(), get_rows::execute([$cmid + 100000]));
        $this->assertSame(0, $rows['count']);
    }

    /**
     * A view's frame lists the cmids to fetch once it has more rows than one batch; a small view keeps them inline.
     */
    public function test_frame_defers_large_views(): void {
        $this->hub();
        $userid = (int)$this->user()->id;
        $context = (new \block_le_hub_dashboard\local\dashboard($userid))->export(true);
        $this->assertTrue($context['loading']);
        $this->assertNotEmpty($context['cmids']);
        $this->assertSame(20, $context['budget']);
        foreach ($context['groups'] as $group) {
            $this->assertSame([], $group['rows']);
        }
        $context = (new \block_le_hub_dashboard\local\dashboard($userid))->export(false);
        $this->assertFalse($context['loading']);
    }


    /**
     * A module added by code outside the hub's categories (C1) stays in the view but the editor marks it.
     */
    public function test_editor_marks_a_module_outside_the_hubs_categories(): void {
        global $DB;
        $this->hub();
        $userid = (int)$this->user()->id;
        $view = views::current($userid);
        $his = (int)$DB->get_field('course', 'id', ['shortname' => 'HIS1']);
        $tree = $view->tree;
        $tree['items'][] = ['type' => 'module', 'values' => ['HIS1']];
        views::set_conditions((int)$view->id, $userid, $tree);
        $reply = external_api::clean_returnvalue(get_view::execute_returns(), get_view::execute(-1, -1, '', 0, true));
        $this->assertStringContainsString('HIS1', $reply['editor']);
        $this->assertStringNotContainsString('hub-outside', $reply['editor']);

        $bio = $DB->get_field('course', 'category', ['shortname' => 'BIO1']);
        set_config('categories', $bio, 'block_le_hub_dashboard');
        \block_le_hub_dashboard\local\categories::reset();
        $reply = external_api::clean_returnvalue(get_view::execute_returns(), get_view::execute(-1, -1, '', 0, true));
        $this->assertStringContainsString("HIS1 is outside the hub's categories", html_entity_decode($reply['editor'], ENT_QUOTES));
        $lines = views::current($userid)->tree['items'];
        $this->assertSame([$his], end($lines)['values']);
    }

    /**
     * A line's sample (N7), a view's file and bringing a file in (N8): each works on the user's own views only, and
     * a check changes nothing until it is confirmed.
     */
    public function test_sample_export_and_import(): void {
        global $DB;
        $this->hub();
        $userid = (int)$this->user()->id;
        $science = $DB->get_field('course_categories', 'id', ['idnumber' => 'SCI']);
        $viewid = views::create($userid, 'Science maths');
        views::set_conditions($viewid, $userid, ['op' => 'all', 'items' => [
            ['type' => 'dept', 'values' => [(int)$science]],
            ['type' => 'starts', 'values' => ['MTH'], 'name' => 'Maths codes'],
        ]]);

        $sample = external_api::clean_returnvalue(sample::execute_returns(), sample::execute($viewid, '1'));
        $this->assertContains('MTH2003', $sample['codes']);
        $this->assertSame($sample['count'], count($sample['codes']) + $sample['more']);
        $whole = external_api::clean_returnvalue(sample::execute_returns(), sample::execute($viewid, ''));
        $this->assertLessThanOrEqual($sample['count'], $whole['count']);

        $file = external_api::clean_returnvalue(export_views::execute_returns(), export_views::execute($viewid));
        $this->assertSame('Science maths.json', $file['filename']);
        $this->assertSame('Maths codes', json_decode($file['json'], true)['conditions']['of'][1]['name']);
        $all = external_api::clean_returnvalue(export_views::execute_returns(), export_views::execute());
        $this->assertSame('hub-views.json', $all['filename']);
        $this->assertCount(count(views::all($userid)), json_decode($all['json'], true)['views']);

        $before = count(views::all($userid));
        $check = external_api::clean_returnvalue(import_view::execute_returns(), import_view::execute($file['json']));
        $this->assertTrue($check['ok']);
        $this->assertFalse($check['saved']);
        $this->assertSame('', $check['html']);
        $this->assertCount($before, views::all($userid), 'checking a file saves nothing');

        $saved = external_api::clean_returnvalue(
            import_view::execute_returns(),
            import_view::execute($file['json'], true, -1, -1, '', 0, true)
        );
        $this->assertTrue($saved['saved']);
        [, $state] = self::reply($saved);
        $copy = views::get($state['viewid'], $userid);
        $this->assertSame('Science maths (2)', $copy->name);
        $this->assertSame(views::get($viewid, $userid)->tree, $copy->tree);
        $this->assertStringContainsString('Maths codes', $saved['editor']);

        $bad = external_api::clean_returnvalue(import_view::execute_returns(), import_view::execute('{"format":"other"}', true));
        $this->assertFalse($bad['ok']);
        $this->assertFalse($bad['saved']);
        $this->assertSame('bad', $bad['report'][0]['status']);

        // Somebody else's view is not there to sample or export.
        $this->setUser(\block_le_dashboard\fixture\steps::userid('hubhist'));
        try {
            export_views::execute($viewid);
            $this->fail('another user\'s view was exported');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidrecord', $e->errorcode);
        }
        $this->expectException(\invalid_parameter_exception::class);
        sample::execute($viewid, '');
    }

    /**
     * Every service answers when called the way the page calls it: by name, with the page's state alongside its own
     * arguments. The Ajax layer passes arguments in the declared order, so a method whose signature differs from
     * its declared parameters gets the wrong values (saving a view once failed this way).
     */
    public function test_services_answer_the_pages_calls(): void {
        $this->hub();
        $cmid = (int)\block_le_dashboard\fixture\steps::instance()->cm('Problem sheet 4')->id;
        $_POST['sesskey'] = sesskey();
        $state = ['viewid' => -1, 'yearid' => 0, 'type' => 'summative', 'personid' => 0];
        $calls = [
            'block_le_hub_dashboard_get_view' => [],
            'block_le_hub_dashboard_refresh' => [],
            'block_le_hub_dashboard_get_rows' => ['cmids' => [$cmid]],
            'block_le_hub_dashboard_save_view' => ['action' => 'create', 'viewid' => 0, 'name' => 'Arts team'],
            'block_le_hub_dashboard_ignore' => ['kind' => 'outcm', 'value' => $cmid, 'undo' => false],
            'block_le_hub_dashboard_add_note' => ['cmid' => $cmid, 'note' => 'Chased', 'escalated' => false],
        ];
        foreach ($calls as $name => $args) {
            $reply = external_api::call_external_function($name, $args + $state, false);
            $this->assertFalse($reply['error'], $name . ': ' . ($reply['exception']->message ?? ''));
        }
        $viewid = (int)views::current((int)$this->user()->id)->id;
        $json = export_views::execute($viewid)['json'];
        $calls = [
            'block_le_hub_dashboard_import_view' => ['json' => $json, 'confirm' => true] + $state,
            // These have no state: they look things up, they do not draw the view.
            'block_le_hub_dashboard_find' => ['text' => 'mo'],
            'block_le_hub_dashboard_sample' => ['viewid' => $viewid, 'path' => ''],
            'block_le_hub_dashboard_export_views' => ['viewid' => 0],
        ];
        foreach ($calls as $name => $args) {
            $reply = external_api::call_external_function($name, $args, false);
            $this->assertFalse($reply['error'], $name . ': ' . ($reply['exception']->message ?? ''));
        }
    }

    /**
     * Without hub access every service refuses.
     */
    public function test_services_need_hub_access(): void {
        $this->hub();
        $this->setUser(\block_le_dashboard\fixture\steps::userid('marker1'));
        $this->expectException(\required_capability_exception::class);
        get_view::execute();
    }

    /**
     * The current user.
     *
     * @return \stdClass
     */
    protected function user(): \stdClass {
        global $USER;
        return $USER;
    }
}
