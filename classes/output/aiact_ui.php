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
     * Render one of the coach's templates.
     *
     * @param string $template Template name inside local_lmslabs_coach.
     * @param array $context
     * @return string
     */
    protected static function render(string $template, array $context): string {
        global $OUTPUT;
        return $OUTPUT->render_from_template('local_lmslabs_coach/' . $template, $context);
    }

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
        return self::render('hero', ['eyebrow' => $eyebrow, 'title' => $title, 'sub' => $sub, 'asidehtml' => $aside]);
    }

    /**
     * A card with a heading.
     *
     * @param string $title
     * @param string $body HTML.
     * @param string $intro Optional plain text under the heading.
     * @param array $attrs Optional class and id.
     * @return string
     */
    public static function card(string $title, string $body, string $intro = '', array $attrs = []): string {
        return self::render('card', ['title' => $title, 'intro' => $intro, 'bodyhtml' => $body,
            'class' => $attrs['class'] ?? '', 'id' => $attrs['id'] ?? '']);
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
        return self::render('row', [
            'iconhtml' => icons::icon($icon),
            'tone' => $tone,
            'title' => $title,
            'detail' => $detailhtml ? '' : $detail,
            'detailhtml' => $detailhtml ? $detail : '',
            'actionhtml' => $action,
        ]);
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
        return self::render('tile', ['label' => $label, 'figure' => $figure, 'foothtml' => $foot, 'small' => true]);
    }

    /**
     * A pill.
     *
     * @param string $text
     * @param string $tone
     * @return string
     */
    public static function pill(string $text, string $tone = ''): string {
        return self::render('pill', ['text' => $text, 'class' => trim('lmc-pill ' . $tone), 'iconhtml' => '', 'attributes' => []]);
    }

    /**
     * A button-styled link in its own block.
     *
     * @param \moodle_url $url
     * @param string $text
     * @param string $wrapclass Spacing class for the block.
     * @return string
     */
    public static function button_link(\moodle_url $url, string $text, string $wrapclass = 'lmc-mt-12'): string {
        return self::render('page_link', ['url' => $url->out(false), 'text' => $text, 'class' => 'lmc-btn lmc-btn-sm',
            'wrapclass' => $wrapclass]);
    }

    /**
     * Cards side by side in a responsive grid.
     *
     * @param string $html The cards.
     * @param string $class Extra classes, for example lmc-grid-auto or lmc-grid-3.
     * @return string
     */
    public static function grid(string $html, string $class = 'lmc-grid-auto'): string {
        return self::block($html, trim('lmc-grid ' . $class));
    }

    /**
     * A spaced block around other parts of the page.
     *
     * @param string $html
     * @param string $class Spacing and layout classes.
     * @param string $id Optional anchor.
     * @return string
     */
    public static function block(string $html, string $class = 'lmc-mt-16', string $id = ''): string {
        return self::render('block', ['class' => $class, 'id' => $id, 'bodyhtml' => $html]);
    }
}
