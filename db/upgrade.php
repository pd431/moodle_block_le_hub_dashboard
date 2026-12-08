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

/**
 * Upgrade steps.
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades the plugin: each schema or data change adds a step here.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_block_le_hub_dashboard_upgrade(int $oldversion): bool {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026120800) {
        // A view is a tree of conditions from here on (N1, N10). Saved views are not converted: they are deleted,
        // with their lines and exceptions, and with them each user's note of the view they last had open.
        $DB->delete_records('block_le_hub_dashboard_rule');
        $DB->delete_records('block_le_hub_dashboard_view');
        $DB->delete_records('user_preferences', ['name' => 'block_le_hub_dashboard_view']);

        $table = new xmldb_table('block_le_hub_dashboard_view');
        $field = new xmldb_field('conditions', XMLDB_TYPE_TEXT, null, null, null, null, null, 'allocdays');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_block_savepoint(true, 2026120800, 'le_hub_dashboard');
    }

    return true;
}
