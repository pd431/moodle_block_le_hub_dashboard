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

namespace block_le_hub_dashboard\external;

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use block_le_hub_dashboard\local\transfer;
use block_le_hub_dashboard\local\views;

/**
 * One of the user's views, or all of them, as a file's contents (N8).
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class export_views extends base {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'viewid' => new external_value(PARAM_INT, 'The view, or 0 for every view of the user\'s', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Exports.
     *
     * @param int $viewid
     * @return array
     */
    public static function execute(int $viewid = 0): array {
        $p = self::validate_parameters(self::execute_parameters(), ['viewid' => $viewid]);
        $userid = self::user();
        if ($p['viewid']) {
            $view = views::get((int)$p['viewid'], $userid);
            if (!$view) {
                throw new \moodle_exception('invalidrecord', 'error', '', views::TABLE);
            }
            $data = transfer::export($view);
            $name = clean_filename($view->name);
        } else {
            $data = transfer::export_all($userid);
            $name = 'hub-views';
        }
        return [
            'json' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'filename' => ($name !== '' ? $name : 'hub-view') . '.json',
        ];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'json' => new external_value(PARAM_RAW, 'The file\'s contents'),
            'filename' => new external_value(PARAM_FILE, 'A name for the file'),
        ]);
    }
}
