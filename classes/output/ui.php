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
use moodle_url;

/**
 * Server-rendered Moodle design system (MDS) components for the coach pages.
 *
 * Moodle's design system ships as React components; these render the same anatomy, states and ARIA as plain
 * HTML so they work on Moodle 4.1 to 5.3. Styles live in styles.css and read the --mds-* tokens where the
 * site has them. Use these instead of hand-rolled markup so every badge, dropdown and switch looks and
 * behaves the same.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ui {
    /** @var string[] MDS badge variants. */
    const BADGE_VARIANTS = ['primary', 'secondary', 'success', 'warning', 'danger', 'info'];

    /** @var array Completion states: [badge variant, icon, string]. Labels follow MDS: Not started, In progress, Completed. */
    const STATES = [
        'complete' => ['success', 'check', 'compliance_complete'],
        'inprogress' => ['warning', 'clock', 'compliance_inprogress'],
        'notstarted' => ['secondary', 'circle', 'compliance_notstarted'],
    ];

    /**
     * MDS Badge (subtle, pill): short status, metadata or a count. Not for actions or important messages.
     *
     * @param string $label Already translated, 1 to 2 words.
     * @param string $variant primary, secondary, success, warning, danger or info.
     * @param string|null $icon Optional icon name from {@see icons}; must add meaning, never carry it alone.
     * @param array $attributes Extra attributes, for example a title that explains the rule behind a flag.
     * @return string
     */
    public static function badge(
        string $label,
        string $variant = 'secondary',
        ?string $icon = null,
        array $attributes = []
    ): string {
        $variant = in_array($variant, self::BADGE_VARIANTS, true) ? $variant : 'secondary';
        $class = 'lmc-pill' . ($variant === 'secondary' ? '' : ' is-' . $variant);
        if (!empty($attributes['class'])) {
            $class .= ' ' . $attributes['class'];
        }
        unset($attributes['class']);
        return self::render('pill', [
            'text' => $label,
            'class' => $class,
            'iconhtml' => $icon ? icons::icon($icon, 12) : '',
            'attributes' => self::attributes($attributes),
        ]);
    }

    /**
     * Completion status badge, with one meaning and one colour everywhere the coach shows it.
     *
     * @param string $state complete, inprogress or notstarted.
     * @param string|null $label Override the label, for example with a count.
     * @return string
     */
    public static function status(string $state, ?string $label = null): string {
        [$variant, $icon, $string] = self::STATES[$state] ?? self::STATES['notstarted'];
        return self::badge($label ?? get_string($string, 'local_lmslabs_coach'), $variant, $icon);
    }

    /**
     * MDS Dropdown with single-select items, for filters and sorting outside a form ("Sort by: Last visit").
     * Each item is a link, so the page works without JavaScript once the menu is open, and the selected item
     * shows the MDS trailing check. Inside a form, use {@see select()} instead.
     *
     * @param string $label The trigger label, for example "Sort by".
     * @param moodle_url $base The page URL; each option adds $param to it.
     * @param string $param
     * @param array $options value => label, or value => ['label' => ..., 'description' => ...].
     * @param string $selected
     * @param array $headers Optional value => header text, printed before that option (for grouped menus).
     * @return string
     */
    public static function dropdown(
        string $label,
        moodle_url $base,
        string $param,
        array $options,
        string $selected,
        array $headers = []
    ): string {
        $current = '';
        $items = [];
        foreach ($options as $value => $option) {
            $value = (string) $value;
            $text = is_array($option) ? $option['label'] : $option;
            $isselected = $value === $selected;
            if ($isselected) {
                $current = $text;
            }
            $items[] = [
                'header' => $headers[$value] ?? '',
                'divider' => isset($headers[$value]) && !empty($items),
                'url' => (new moodle_url($base, [$param => $value]))->out(false),
                'text' => $text,
                'description' => is_array($option) ? ($option['description'] ?? '') : '',
                'selected' => $isselected,
            ];
        }
        return self::render('dropdown', [
            'id' => html_writer::random_id('lmc-dd-'),
            'label' => $label,
            'current' => $current,
            'toggle' => self::toggle_attribute(),
            'items' => $items,
        ]);
    }

    /**
     * MDS Select: a native select for picking a value inside a form. Option groups render as optgroups.
     *
     * @param string $name
     * @param array $options value => label, or group label => [value => label].
     * @param string|int|null $selected
     * @param array $attributes Must include an accessible name (aria-label) when there is no visible label.
     * @return string
     */
    public static function select(string $name, array $options, $selected, array $attributes = []): string {
        $items = [];
        foreach ($options as $key => $option) {
            if (is_array($option)) {
                $group = [];
                foreach ($option as $value => $text) {
                    $group[] = self::option((string) $value, $text, $selected);
                }
                $items[] = ['isgroup' => true, 'label' => $key, 'options' => $group];
            } else {
                $items[] = self::option((string) $key, $option, $selected);
            }
        }
        $class = trim('lmc-select custom-select form-select ' . ($attributes['class'] ?? ''));
        unset($attributes['class'], $attributes['name']);
        return self::render('select', [
            'name' => $name,
            'class' => $class,
            'attributes' => self::attributes($attributes),
            'options' => $items,
        ]);
    }

    /**
     * MDS Switch: turns one setting on or off. The label says what is on, never "Enable".
     *
     * @param string $name
     * @param bool $checked
     * @param string $label
     * @param string $help Optional supporting text under the label.
     * @return string
     */
    public static function switch(string $name, bool $checked, string $label, string $help = ''): string {
        return self::render('switch', [
            'name' => $name,
            'id' => html_writer::random_id('lmc-sw-'),
            'checked' => $checked,
            'label' => $label,
            'help' => $help,
        ]);
    }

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
     * Attributes as a list for a template.
     *
     * @param array $attributes name => value
     * @return array
     */
    protected static function attributes(array $attributes): array {
        $list = [];
        foreach ($attributes as $name => $value) {
            if (preg_match('/^[a-z][a-z0-9-]*$/', (string) $name)) {
                $list[] = ['name' => $name, 'value' => (string) $value];
            }
        }
        return $list;
    }

    /**
     * The attribute Moodle's Bootstrap uses for toggles: data-bs-toggle on Moodle 5 (Bootstrap 5), data-toggle before.
     *
     * @return string
     */
    public static function toggle_attribute(): string {
        global $CFG;
        return (int) $CFG->branch >= 500 ? 'data-bs-toggle' : 'data-toggle';
    }

    /**
     * One option, for the select template.
     *
     * @param string $value
     * @param string $text
     * @param string|int|null $selected
     * @return array
     */
    protected static function option(string $value, string $text, $selected): array {
        return ['isgroup' => false, 'value' => $value, 'text' => $text,
            'selected' => $selected !== null && (string) $selected === $value];
    }
}
