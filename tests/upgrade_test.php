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

use block_le_hub_dashboard\local\views;

/**
 * The upgrade to nested conditions (N10): saved views are deleted, not converted, and notes are kept.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::xmldb_block_le_hub_dashboard_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * A site as the build before conditions left it: a view of flat lines, an exception, the view last open and a
     * note. After the upgrade the user has no views, the next visit starts a fresh one, and the note is there.
     */
    public function test_upgrade_to_conditions_removes_views_and_keeps_notes(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/blocks/le_hub_dashboard/db/upgrade.php');
        $this->resetAfterTest();
        $userid = (int)$this->getDataGenerator()->create_user()->id;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table(views::TABLE);
        $dbman->drop_field($table, new \xmldb_field('conditions'));
        $viewid = $DB->insert_record(views::TABLE, ['userid' => $userid, 'name' => 'Science team', 'allocdays' => 30,
            'timecreated' => 1, 'timemodified' => 1]);
        foreach ([['cat', 3], ['starts', 'MTH'], ['outcm', 12]] as [$kind, $value]) {
            $DB->insert_record(views::RULES, ['viewid' => $viewid, 'kind' => $kind, 'value' => $value]);
        }
        set_user_preference('block_le_hub_dashboard_view', $viewid, $userid);
        $noteid = $DB->insert_record('block_le_hub_dashboard_note', ['cmid' => 12, 'userid' => $userid,
            'note' => 'Chased the convenor', 'escalated' => 0, 'timecreated' => 1]);

        // The site is on the build before, whatever build these tests were installed from.
        set_config('version', 2026111600, 'block_le_hub_dashboard');

        $this->assertTrue(xmldb_block_le_hub_dashboard_upgrade(2026111600));

        $this->assertTrue($dbman->field_exists($table, new \xmldb_field('conditions')));
        $this->assertSame(0, $DB->count_records(views::TABLE));
        $this->assertSame(0, $DB->count_records(views::RULES));
        $this->assertFalse($DB->record_exists('user_preferences', ['name' => 'block_le_hub_dashboard_view']));
        $this->assertSame('Chased the convenor', $DB->get_field('block_le_hub_dashboard_note', 'note', ['id' => $noteid]));
        $this->assertSame([], views::all($userid));
    }
}
