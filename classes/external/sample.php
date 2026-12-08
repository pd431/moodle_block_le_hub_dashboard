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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use block_le_hub_dashboard\local\conditions;
use block_le_hub_dashboard\local\views;

/**
 * A sample of the modules one line or set of a view's conditions selects on its own (N7).
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sample extends base {
    /** How many module codes a sample lists. */
    const SIZE = 6;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'viewid' => new external_value(PARAM_INT, 'The view'),
            'path' => new external_value(PARAM_RAW_TRIMMED, 'The node: "" for the whole view, "0.2" for a nested one'),
        ]);
    }

    /**
     * Samples.
     *
     * @param int $viewid
     * @param string $path
     * @return array
     */
    public static function execute(int $viewid, string $path): array {
        $p = self::validate_parameters(self::execute_parameters(), ['viewid' => $viewid, 'path' => $path]);
        $userid = self::user();
        $view = views::get((int)$p['viewid'], $userid);
        $node = $view && preg_match('/^(\d+(\.\d+)*)?$/', $p['path']) ? conditions::at($view->tree, $p['path']) : null;
        if (!$node) {
            throw new \invalid_parameter_exception('No such line in this view');
        }
        [$count, $codes] = views::node_sample($node, time(), self::SIZE);
        return ['count' => $count, 'codes' => $codes, 'more' => max(0, $count - count($codes))];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'count' => new external_value(PARAM_INT, 'How many modules match'),
            'codes' => new external_multiple_structure(new external_value(PARAM_TEXT, 'A module code')),
            'more' => new external_value(PARAM_INT, 'How many more match than are listed'),
        ]);
    }
}
