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
use block_le_hub_dashboard\local\config;
use block_le_hub_dashboard\local\transfer;

/**
 * Checks an exported view against this site and, when asked, saves it as a new view of the user's (N8).
 *
 * @package    block_le_hub_dashboard
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_view extends base {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'json' => new external_value(PARAM_RAW, 'The file\'s contents'),
            'confirm' => new external_value(PARAM_BOOL, 'Save it; else only report what would come in', VALUE_DEFAULT, false),
        ] + self::state_parameters());
    }

    /**
     * Checks, and saves when confirmed.
     *
     * @param string $json
     * @param bool $confirm
     * @param int $viewid
     * @param int $yearid
     * @param string $type
     * @param int $personid
     * @param bool $witheditor
     * @return array
     */
    public static function execute(
        string $json,
        bool $confirm = false,
        int $viewid = -1,
        int $yearid = -1,
        string $type = '',
        int $personid = 0,
        bool $witheditor = false
    ): array {
        $p = self::validate_parameters(self::execute_parameters(), ['json' => $json, 'confirm' => $confirm,
            'viewid' => $viewid, 'yearid' => $yearid, 'type' => $type, 'personid' => $personid,
            'witheditor' => $witheditor]);
        $userid = self::user();
        $read = transfer::read($p['json'], $userid);
        $out = ['ok' => $read['ok'], 'saved' => false, 'report' => $read['report'], 'html' => '', 'state' => '',
            'editor' => ''];
        if ($read['ok'] && $p['confirm']) {
            $open = transfer::save($read['views'], $userid);
            config::set_preference('view', $open, $userid);
            $out = ['saved' => true] + self::render(self::dashboard($userid, ['viewid' => $open,
                'yearid' => $p['yearid'], 'type' => $p['type'], 'personid' => 0]), (bool)$p['witheditor']) + $out;
        }
        return $out;
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether the file is a view that can come in'),
            'saved' => new external_value(PARAM_BOOL, 'Whether it was saved'),
            'report' => new external_multiple_structure(new external_single_structure([
                'status' => new external_value(PARAM_ALPHA, 'ok, warn or bad'),
                'text' => new external_value(PARAM_TEXT, 'What was found'),
            ])),
            'html' => new external_value(PARAM_RAW, 'Rendered dashboard, when saved'),
            'state' => new external_value(PARAM_RAW, 'The state shown, as JSON, when saved'),
            'editor' => new external_value(PARAM_RAW, 'The rendered view editor, when saved and asked for'),
        ]);
    }
}
