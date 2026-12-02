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

use html_writer;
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
        $plugin = 'local_lmslabs_coach';
        $rows = '';
        foreach (aiact::controls() as $c) {
            $rows .= ui::row($c['ok'] ? 'check' : 'alert', $c['ok'] ? 'is-success' : 'is-warning', $c['title'], $c['detail']);
        }
        $head = html_writer::div(
            html_writer::div(
                html_writer::tag('p', get_string('aiact_eyebrow', $plugin), ['class' => 'lmc-eyebrow']) .
                html_writer::tag('h3', get_string('aiact_panel_title', $plugin), ['class' => 'lmc-h2']) .
                html_writer::tag('p', s(get_string('aiact_panel_sub', $plugin)), ['class' => 'lmc-small lmc-muted',
                    'style' => 'margin:4px 0 0']),
            ) .
            html_writer::div(
                ui::pill(get_string('aiact_tile_class_value', $plugin), 'is-warning') .
                ui::pill(get_string('aiact_aligned', $plugin), 'is-success'),
                'd-flex',
                ['style' => 'gap:8px;flex-wrap:wrap;align-items:flex-start']
            ),
            'lmc-card-head',
            ['style' => 'align-items:flex-start;gap:16px;margin-bottom:12px']
        );
        $links = html_writer::div(
            html_writer::link(
                new \moodle_url('/local/lmslabs_coach/aiact.php'),
                get_string('aiact_open_overview', $plugin),
                ['class' => 'lmc-btn lmc-btn-primary lmc-btn-sm']
            ) .
            html_writer::link(
                new \moodle_url('/local/lmslabs_coach/reports.php'),
                get_string('reports_title', $plugin),
                ['class' => 'lmc-btn lmc-btn-sm']
            ) .
            html_writer::link(
                new \moodle_url('/local/lmslabs_coach/about.php'),
                get_string('about_title', $plugin),
                ['class' => 'lmc-btn lmc-btn-sm']
            ),
            'd-flex',
            ['style' => 'gap:8px;flex-wrap:wrap;margin-top:12px']
        );
        return html_writer::div(
            html_writer::div($head . $rows . $links, 'lmc-card lmc-aiact-panel'),
            'lmc',
            ['style' => '--lmc-accent: ' . \local_lmslabs_coach\output\panel::accent() . ';margin:8px 0 24px']
        );
    }
}
