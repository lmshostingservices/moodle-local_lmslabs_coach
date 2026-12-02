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

namespace local_lmslabs_coach\output;

use html_writer;

/**
 * Small building blocks for the AI transparency pages (about, AI Act overview, reported replies).
 *
 * Uses only the coach's existing lmc-* classes so the pages match the rest of the coach.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class aiact_ui {
    /**
     * Open the page wrapper.
     *
     * @return string
     */
    public static function start(): string {
        return html_writer::start_div('lmc', ['style' => '--lmc-accent: ' . panel::accent() . ';']) .
            html_writer::start_div('lmc-page');
    }

    /**
     * Close the page wrapper.
     *
     * @return string
     */
    public static function end(): string {
        return html_writer::end_div() . html_writer::end_div();
    }

    /**
     * Page hero.
     *
     * @param string $eyebrow
     * @param string $title
     * @param string $sub
     * @param string $aside Extra HTML on the right (pills).
     * @return string
     */
    public static function hero(string $eyebrow, string $title, string $sub, string $aside = ''): string {
        return html_writer::tag('header', html_writer::div(
            html_writer::tag('p', s($eyebrow), ['class' => 'lmc-eyebrow']) .
            html_writer::tag('h1', s($title), ['class' => 'lmc-h1']) .
            html_writer::tag('p', s($sub), ['class' => 'lmc-sub'])
        ) . ($aside ? html_writer::div($aside, 'd-flex', ['style' => 'gap:8px;flex-wrap:wrap']) : ''), ['class' => 'lmc-hero']);
    }

    /**
     * A card with a heading.
     *
     * @param string $title
     * @param string $body HTML.
     * @param string $intro Optional plain text under the heading.
     * @param array $attrs
     * @return string
     */
    public static function card(string $title, string $body, string $intro = '', array $attrs = []): string {
        return html_writer::tag(
            'section',
            html_writer::tag('h2', s($title), ['class' => 'lmc-h2', 'style' => 'margin-bottom:' . ($intro ? '4px' : '12px')]) .
            ($intro ? html_writer::tag('p', s($intro), ['class' => 'lmc-muted lmc-small', 'style' => 'margin:0 0 12px']) : '') .
            $body,
            ['class' => 'lmc-card' . (isset($attrs['class']) ? ' ' . $attrs['class'] : '')] + $attrs
        );
    }

    /**
     * One row with an icon, a title and a detail line.
     *
     * @param string $icon Icon name from icons::MAP.
     * @param string $tone '', is-success, is-warning, is-danger or is-accent.
     * @param string $title Plain text.
     * @param string $detail Plain text, or HTML when $detailhtml is true.
     * @param string $action HTML on the right.
     * @param bool $detailhtml
     * @return string
     */
    public static function row(
        string $icon,
        string $tone,
        string $title,
        string $detail,
        string $action = '',
        bool $detailhtml = false
    ): string {
        return html_writer::div(
            html_writer::span(icons::icon($icon), 'lmc-item-icon ' . $tone) .
            html_writer::div(
                html_writer::div(s($title), 'lmc-item-title') .
                ($detail !== '' ? html_writer::div($detailhtml ? $detail : s($detail), 'lmc-item-meta') : ''),
                'lmc-item-body'
            ) . $action,
            'lmc-check'
        );
    }

    /**
     * A row whose title and detail are the language strings $key and $key_desc.
     *
     * @param string $icon
     * @param string $tone
     * @param string $key
     * @return string
     */
    public static function strrow(string $icon, string $tone, string $key): string {
        return self::row($icon, $tone, get_string($key, 'local_lmslabs_coach'), get_string($key . '_desc', 'local_lmslabs_coach'));
    }

    /**
     * A stat tile.
     *
     * @param string $label
     * @param string $figure
     * @param string $foot HTML.
     * @return string
     */
    public static function tile(string $label, string $figure, string $foot = ''): string {
        return html_writer::div(
            html_writer::div(s($label), 'lmc-label') .
            html_writer::div(s($figure), 'lmc-figure', ['style' => 'font-size:22px']) .
            ($foot ? html_writer::div($foot, 'lmc-small lmc-muted') : ''),
            'lmc-card'
        );
    }

    /**
     * A pill.
     *
     * @param string $text
     * @param string $tone
     * @return string
     */
    public static function pill(string $text, string $tone = ''): string {
        return html_writer::span(s($text), 'lmc-pill ' . $tone);
    }
}
