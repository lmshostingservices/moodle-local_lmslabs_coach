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

namespace local_lmslabs_coach\admin;

use local_lmslabs_coach\local\aiact;
use local_lmslabs_coach\output\aiact_ui as ui;

/**
 * The EU AI Act status card at the top of the AI Act section on the settings page. Stores nothing.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_aiact_panel extends \admin_setting {
    /**
     * Constructor.
     *
     * @param string $name
     */
    public function __construct(string $name) {
        $this->nosave = true;
        parent::__construct($name, '', '', '');
    }

    /**
     * Nothing to read.
     *
     * @return bool
     */
    public function get_setting() {
        return true;
    }

    /**
     * Nothing to read.
     *
     * @return bool
     */
    public function get_defaultsetting() {
        return true;
    }

    /**
     * Nothing to save.
     *
     * @param mixed $data
     * @return string
     */
    public function write_setting($data) {
        return '';
    }

    /**
     * The card.
     *
     * @param mixed $data
     * @param string $query
     * @return string
     */
    public function output_html($data, $query = '') {
        global $OUTPUT;
        $plugin = 'local_lmslabs_coach';
        $rows = '';
        foreach (aiact::controls() as $c) {
            $rows .= ui::row($c['ok'] ? 'check' : 'alert', $c['ok'] ? 'is-success' : 'is-warning', $c['title'], $c['detail']);
        }
        $links = [
            ['url' => (new \moodle_url('/local/lmslabs_coach/aiact.php'))->out(false),
                'label' => get_string('aiact_open_overview', $plugin), 'primary' => true],
            ['url' => (new \moodle_url('/local/lmslabs_coach/reports.php'))->out(false),
                'label' => get_string('reports_title', $plugin), 'primary' => false],
            ['url' => (new \moodle_url('/local/lmslabs_coach/about.php'))->out(false),
                'label' => get_string('about_title', $plugin), 'primary' => false],
        ];
        $accent = \local_lmslabs_coach\output\panel::accent();
        return $OUTPUT->render_from_template('local_lmslabs_coach/aiact_panel', [
            'accentstyle' => $accent ? '--lmc-accent: ' . $accent . ';' : '',
            'pillshtml' => ui::pill(get_string('aiact_tile_class_value', $plugin), 'is-warning') .
                ui::pill(get_string('aiact_aligned', $plugin), 'is-success'),
            'rowshtml' => $rows,
            'links' => $links,
        ]);
    }
}
