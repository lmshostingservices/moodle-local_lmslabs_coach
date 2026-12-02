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

namespace local_lmslabs_coach\local;

/**
 * Course material as plain, structured content, so the learner's own AI tool can present it natively (in the
 * learner's chosen style) instead of framing a Moodle page.
 *
 * Only what the learner can already read in Moodle comes back: the activity must be visible to them, they need the
 * activity's view capability, the trainer must allow it (help level setting "Show in the learner's AI"), and nothing
 * comes back while an exam lock is on. Assessments only give their instructions, never questions: quizzes and
 * assignments are done in Moodle.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class material {
    /** @var string[] Activities whose whole material can be read in the AI tool. */
    const READABLE = ['page', 'book', 'label', 'lesson', 'url', 'glossary', 'folder', 'resource'];

    /** @var string[] Activities that give only their description and instructions: the work itself stays in Moodle. */
    const INSTRUCTIONS_ONLY = ['quiz', 'assign', 'workshop', 'h5pactivity', 'scorm', 'forum', 'feedback', 'choice',
        'data', 'wiki', 'lti', 'chat', 'survey', 'imscp', 'bigbluebuttonbn'];

    /** @var int Upper bound on blocks per activity, so a huge book can't flood a reply. */
    const MAX_BLOCKS = 1500;

    /** @var int Glossary entries read at most. */
    const MAX_ENTRIES = 60;

    /**
     * Why an activity's material can't be shown in the AI tool, or null when it can.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return string|null A reason code: hidden, notallowed, examlock, password, unsupported.
     */
    public static function blocked(\cm_info $cm, int $userid): ?string {
        global $DB;
        if (!$cm->uservisible || !$cm->has_view() && $cm->modname !== 'label') {
            return 'hidden';
        }
        $context = \context_module::instance($cm->id);
        $viewcap = 'mod/' . $cm->modname . ':view';
        if (get_capability_info($viewcap) && !has_capability($viewcap, $context, $userid)) {
            return 'hidden';
        }
        if (!policy::settings_for_cm($cm)['material']) {
            return 'notallowed';
        }
        if (review::exam_lock((int) $cm->course, $userid) !== null) {
            return 'examlock';
        }
        if ($cm->modname === 'lesson') {
            $lesson = $DB->get_record('lesson', ['id' => $cm->instance], 'id, usepassword, available, deadline');
            if ($lesson && $lesson->usepassword) {
                return 'password';
            }
        }
        if (!in_array($cm->modname, self::READABLE, true) && !in_array($cm->modname, self::INSTRUCTIONS_ONLY, true)) {
            return 'unsupported';
        }
        return null;
    }

    /**
     * Everything readable in a course, by section, with minutes and whether it can be read in the AI tool.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array
     */
    public static function course_list(\stdClass $course, int $userid): array {
        $modinfo = get_fast_modinfo($course, $userid);
        $completion = new \completion_info($course);
        $sections = [];
        $examlock = review::exam_lock((int) $course->id, $userid);
        foreach ($modinfo->get_section_info_all() as $section) {
            if (!$section->uservisible) {
                continue;
            }
            $items = [];
            foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
                $cm = $modinfo->get_cm($cmid);
                if (!$cm->uservisible || in_array($cm->modname, ['subsection', 'qbank'], true)) {
                    continue;
                }
                $blocked = $examlock !== null ? 'examlock' : self::blocked($cm, $userid);
                $done = false;
                if ($completion->is_enabled($cm)) {
                    $done = in_array(
                        (int) $completion->get_data($cm, false, $userid)->completionstate,
                        [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS],
                        true
                    );
                }
                $items[] = [
                    'cmid' => (int) $cm->id,
                    'name' => $cm->get_formatted_name(),
                    'modname' => $cm->modname,
                    'kind' => in_array($cm->modname, self::READABLE, true) ? 'read' : 'do',
                    'minutes' => activity::estimate_minutes($cm),
                    'done' => $done,
                    'inai' => $blocked === null,
                    'reason' => $blocked ? get_string('mat_blocked_' . $blocked, 'local_lmslabs_coach') : '',
                    'url' => $cm->url ? $cm->url->out(false) : '',
                ];
            }
            if ($items) {
                $sections[] = ['section' => (int) $section->section, 'name' => get_section_name($course, $section),
                    'activities' => $items];
            }
        }
        return [
            'courseid' => (int) $course->id,
            'course' => format_string($course->fullname),
            'examlock' => $examlock ?? '',
            'style' => learning_style::get($userid),
            'sections' => $sections,
        ];
    }

    /**
     * One part of an activity's material, split to the learner's chunk size.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $part Zero based.
     * @param string $chunk short, standard or long; empty for the learner's own choice.
     * @return array
     */
    public static function part(\cm_info $cm, int $userid, int $part = 0, string $chunk = ''): array {
        $blocked = self::blocked($cm, $userid);
        if ($blocked !== null) {
            throw new \moodle_exception('mat_blocked_' . $blocked, 'local_lmslabs_coach', '', $cm->get_formatted_name());
        }
        $style = learning_style::get($userid);
        if ($chunk !== '' && isset(learning_style::CHUNKS[$chunk])) {
            $style['chunk'] = $chunk;
        }
        $blocks = self::blocks($cm);
        $parts = self::split($blocks, learning_style::words($style['chunk']));
        $total = count($parts);
        $part = max(0, min($total - 1, $part));
        $current = $parts[$part];
        if ($total === 1 && !$current['blocks'] || ($total === 1 && ($current['blocks'][0]['type'] ?? '') !== 'heading')) {
            $current['title'] = $cm->get_formatted_name();
            $parts[0]['title'] = $current['title'];
        }
        $words = 0;
        foreach ($current['blocks'] as $block) {
            $words += self::words($block);
        }
        $settings = policy::settings_for_cm($cm);
        return [
            'cmid' => (int) $cm->id,
            'name' => $cm->get_formatted_name(),
            'modname' => $cm->modname,
            'type' => get_string('modulename', $cm->modname),
            'kind' => in_array($cm->modname, self::READABLE, true) ? 'read' : 'do',
            'url' => $cm->url ? $cm->url->out(false) : (new \moodle_url('/course/view.php', ['id' => $cm->course]))->out(false),
            'part' => $part,
            'parts' => $total,
            'title' => $current['title'],
            'minutes' => max(1, (int) ceil($words / 200)),
            'totalminutes' => activity::estimate_minutes($cm),
            'blocks' => $current['blocks'],
            'outline' => array_map(fn($p) => $p['title'], $parts),
            'style' => $style,
            'guidance' => learning_style::guidance($style),
            'help' => ['policy' => $settings['policy'], 'label' => policy::label($settings['policy']),
                'maxrung' => $settings['maxrung']],
            'note' => in_array($cm->modname, self::READABLE, true) ? '' :
                get_string('mat_note_do', 'local_lmslabs_coach'),
            'canmarkread' => self::can_mark_read($cm, $userid),
        ];
    }

    /**
     * Whether reading the material in the AI tool can count as viewing it in Moodle.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return bool
     */
    public static function can_mark_read(\cm_info $cm, int $userid): bool {
        return in_array($cm->modname, ['page', 'book', 'url', 'resource', 'folder', 'label', 'glossary'], true)
            && self::blocked($cm, $userid) === null;
    }

    /**
     * Record that the learner read the material in their AI tool: Moodle's own view event and view completion, as if
     * they had opened the page. Never ticks other completion rules.
     *
     * @param \cm_info $cm
     * @param \stdClass $course
     * @return bool Whether the activity is now complete for the learner.
     */
    public static function record_read(\cm_info $cm, \stdClass $course): bool {
        global $CFG, $DB, $USER;
        if (!self::can_mark_read($cm, (int) $USER->id)) {
            throw new \moodle_exception('mat_cantmark', 'local_lmslabs_coach');
        }
        $context = \context_module::instance($cm->id);
        $record = $DB->get_record($cm->modname, ['id' => $cm->instance], '*', MUST_EXIST);
        switch ($cm->modname) {
            case 'page':
                require_once($CFG->dirroot . '/mod/page/lib.php');
                page_view($record, $course, $cm, $context);
                break;
            case 'url':
                require_once($CFG->dirroot . '/mod/url/lib.php');
                url_view($record, $course, $cm, $context);
                break;
            case 'resource':
                require_once($CFG->dirroot . '/mod/resource/lib.php');
                resource_view($record, $course, $cm, $context);
                break;
            case 'folder':
                require_once($CFG->dirroot . '/mod/folder/lib.php');
                folder_view($record, $course, $cm, $context);
                break;
            case 'book':
                require_once($CFG->dirroot . '/mod/book/lib.php');
                $chapters = $DB->get_records('book_chapters', ['bookid' => $record->id, 'hidden' => 0], 'pagenum', 'id');
                // Book completion on view needs the last chapter seen, as when paging through it in Moodle.
                $last = $chapters ? $DB->get_record('book_chapters', ['id' => array_key_last($chapters)]) : null;
                book_view($record, $last ?: null, true, $course, $cm, $context);
                break;
            case 'glossary':
                require_once($CFG->dirroot . '/mod/glossary/lib.php');
                glossary_view($record, $course, $cm, $context, 'letter');
                break;
            default:
                $completion = new \completion_info($course);
                $completion->set_module_viewed($cm);
        }
        $completion = new \completion_info($course);
        if (!$completion->is_enabled($cm)) {
            return false;
        }
        $state = (int) $completion->get_data($cm, false, (int) $USER->id)->completionstate;
        return in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
    }

    /**
     * The activity's material as blocks, before chunking.
     *
     * @param \cm_info $cm
     * @return array
     */
    public static function blocks(\cm_info $cm): array {
        global $DB;
        $context = \context_module::instance($cm->id);
        $blocks = [];
        $intro = function (string $table) use ($cm, $context, $DB): array {
            $record = $DB->get_record($table, ['id' => $cm->instance], 'id, intro, introformat');
            if (!$record || trim(strip_tags((string) $record->intro, '<img>')) === '') {
                return [];
            }
            $html = file_rewrite_pluginfile_urls($record->intro, 'pluginfile.php', $context->id, 'mod_' . $table, 'intro', null);
            return self::html_blocks(format_text($html, $record->introformat, ['context' => $context, 'noclean' => false]));
        };
        switch ($cm->modname) {
            case 'page':
                $page = $DB->get_record('page', ['id' => $cm->instance], 'id, content, contentformat, revision', MUST_EXIST);
                $html = file_rewrite_pluginfile_urls(
                    $page->content,
                    'pluginfile.php',
                    $context->id,
                    'mod_page',
                    'content',
                    $page->revision
                );
                $blocks = self::html_blocks(format_text($html, $page->contentformat, ['context' => $context]));
                break;
            case 'label':
                $label = $DB->get_record('label', ['id' => $cm->instance], 'id, intro, introformat', MUST_EXIST);
                $html = file_rewrite_pluginfile_urls($label->intro, 'pluginfile.php', $context->id, 'mod_label', 'intro', null);
                $blocks = self::html_blocks(format_text($html, $label->introformat, ['context' => $context]));
                break;
            case 'book':
                $chapters = $DB->get_records(
                    'book_chapters',
                    ['bookid' => $cm->instance, 'hidden' => 0],
                    'pagenum',
                    'id, title, content, contentformat, subchapter'
                );
                foreach ($chapters as $chapter) {
                    $blocks[] = ['type' => 'heading', 'level' => $chapter->subchapter ? 3 : 2,
                        'text' => format_string($chapter->title, true, ['context' => $context]), 'break' => true];
                    $html = file_rewrite_pluginfile_urls(
                        $chapter->content,
                        'pluginfile.php',
                        $context->id,
                        'mod_book',
                        'chapter',
                        $chapter->id
                    );
                    $blocks = array_merge($blocks, self::html_blocks(format_text(
                        $html,
                        $chapter->contentformat,
                        ['context' => $context]
                    )));
                }
                break;
            case 'lesson':
                $blocks = $intro('lesson');
                // Content pages only (LESSON_PAGE_BRANCHTABLE = 20). Question pages are the lesson's own check.
                $pages = $DB->get_records(
                    'lesson_pages',
                    ['lessonid' => $cm->instance, 'qtype' => 20],
                    'id',
                    'id, prevpageid, title, contents, contentsformat'
                );
                foreach (self::lesson_order($pages) as $page) {
                    $blocks[] = ['type' => 'heading', 'level' => 2,
                        'text' => format_string($page->title, true, ['context' => $context]), 'break' => true];
                    $html = file_rewrite_pluginfile_urls(
                        $page->contents,
                        'pluginfile.php',
                        $context->id,
                        'mod_lesson',
                        'page_contents',
                        $page->id
                    );
                    $blocks = array_merge($blocks, self::html_blocks(format_text(
                        $html,
                        $page->contentsformat,
                        ['context' => $context]
                    )));
                }
                break;
            case 'url':
                $blocks = $intro('url');
                $url = $DB->get_field('url', 'externalurl', ['id' => $cm->instance]);
                $blocks[] = ['type' => 'link', 'text' => $cm->get_formatted_name(), 'url' => clean_param($url, PARAM_URL)];
                break;
            case 'glossary':
                $blocks = $intro('glossary');
                $entries = $DB->get_records(
                    'glossary_entries',
                    ['glossaryid' => $cm->instance, 'approved' => 1],
                    'concept',
                    'id, concept, definition, definitionformat',
                    0,
                    self::MAX_ENTRIES
                );
                $items = [];
                foreach ($entries as $entry) {
                    $items[] = ['term' => format_string($entry->concept, true, ['context' => $context]),
                        'text' => compat::text(format_text(
                            $entry->definition,
                            $entry->definitionformat,
                            ['context' => $context]
                        ), 600)];
                }
                if ($items) {
                    $blocks[] = ['type' => 'terms', 'items' => $items];
                }
                break;
            case 'folder':
            case 'resource':
                $blocks = $intro($cm->modname);
                $fs = get_file_storage();
                $files = [];
                foreach (
                    $fs->get_area_files(
                        $context->id,
                        'mod_' . $cm->modname,
                        'content',
                        false,
                        'sortorder DESC, filepath, filename',
                        false
                    ) as $file
                ) {
                    $files[] = ['name' => $file->get_filepath() === '/' ? $file->get_filename()
                        : ltrim($file->get_filepath(), '/') . $file->get_filename(),
                        'size' => display_size($file->get_filesize())];
                    if ($cm->modname === 'resource') {
                        break;
                    }
                }
                if ($files) {
                    $blocks[] = ['type' => 'files', 'items' => $files,
                        'text' => get_string('mat_files_open', 'local_lmslabs_coach')];
                }
                break;
            default:
                // Assessments and interactive activities: the description and instructions only.
                $blocks = $intro($cm->modname);
                if ($cm->modname === 'assign') {
                    $assign = $DB->get_record('assign', ['id' => $cm->instance], 'id, activity, activityformat');
                    if ($assign && trim(strip_tags((string) $assign->activity)) !== '') {
                        $html = file_rewrite_pluginfile_urls(
                            $assign->activity,
                            'pluginfile.php',
                            $context->id,
                            'mod_assign',
                            'activityattachment',
                            null
                        );
                        $blocks = array_merge($blocks, self::html_blocks(format_text(
                            $html,
                            $assign->activityformat,
                            ['context' => $context]
                        )));
                    }
                }
        }
        if (!$blocks) {
            $blocks[] = ['type' => 'paragraph', 'text' => get_string('mat_empty', 'local_lmslabs_coach')];
        }
        return array_slice($blocks, 0, self::MAX_BLOCKS);
    }

    /**
     * Lesson content pages in the order the lesson links them (prevpageid chain), falling back to id order.
     *
     * @param array $pages
     * @return array
     */
    protected static function lesson_order(array $pages): array {
        $byprev = [];
        foreach ($pages as $page) {
            $byprev[(int) $page->prevpageid][] = $page;
        }
        $ordered = [];
        $seen = [];
        foreach ($pages as $page) {
            if (isset($pages[$page->prevpageid]) || isset($seen[$page->id])) {
                continue;
            }
            // A chain start: walk forward through content pages.
            $current = $page;
            while ($current && !isset($seen[$current->id])) {
                $seen[$current->id] = true;
                $ordered[] = $current;
                $current = $byprev[(int) $current->id][0] ?? null;
            }
        }
        foreach ($pages as $page) {
            if (!isset($seen[$page->id])) {
                $ordered[] = $page;
            }
        }
        return $ordered;
    }

    /**
     * Turn formatted HTML into blocks: heading, paragraph, list, quote, code, table, image (alt text), media, link.
     *
     * @param string $html
     * @return array
     */
    public static function html_blocks(string $html): array {
        global $CFG;
        if (trim($html) === '') {
            return [];
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="lmc-root">' . $html . '</div>', LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('lmc-root');
        if (!$root) {
            $text = compat::text($html, 4000);
            return $text !== '' ? [['type' => 'paragraph', 'text' => $text]] : [];
        }
        $blocks = [];
        self::walk($root, $blocks, rtrim($CFG->wwwroot, '/'));
        return $blocks;
    }

    /**
     * Walk the DOM, adding blocks.
     *
     * @param \DOMNode $node
     * @param array $blocks
     * @param string $wwwroot
     * @return void
     */
    protected static function walk(\DOMNode $node, array &$blocks, string $wwwroot): void {
        $inline = '';
        $flush = function () use (&$inline, &$blocks) {
            $text = self::squash($inline);
            if ($text !== '') {
                $blocks[] = ['type' => 'paragraph', 'text' => $text];
            }
            $inline = '';
        };
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $inline .= $child->textContent;
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            switch ($tag) {
                case 'h1':
                case 'h2':
                case 'h3':
                case 'h4':
                case 'h5':
                case 'h6':
                    $flush();
                    $text = self::squash($child->textContent);
                    if ($text !== '') {
                        $blocks[] = ['type' => 'heading', 'level' => max(2, min(4, (int) $tag[1])), 'text' => $text];
                    }
                    break;
                case 'p':
                    $flush();
                    $text = self::squash(self::inline_text($child));
                    if ($text !== '') {
                        $blocks[] = ['type' => 'paragraph', 'text' => $text];
                    }
                    self::images($child, $blocks);
                    break;
                case 'ul':
                case 'ol':
                    $flush();
                    $items = [];
                    foreach ($child->childNodes as $li) {
                        if ($li instanceof \DOMElement && strtolower($li->tagName) === 'li') {
                            $text = self::squash(self::inline_text($li));
                            if ($text !== '') {
                                $items[] = $text;
                            }
                        }
                    }
                    if ($items) {
                        $blocks[] = ['type' => 'list', 'ordered' => $tag === 'ol', 'items' => array_slice($items, 0, 60)];
                    }
                    break;
                case 'blockquote':
                    $flush();
                    $text = self::squash($child->textContent);
                    if ($text !== '') {
                        $blocks[] = ['type' => 'quote', 'text' => $text];
                    }
                    break;
                case 'pre':
                    $flush();
                    $blocks[] = ['type' => 'code', 'text' => \core_text::substr(trim($child->textContent), 0, 4000)];
                    break;
                case 'table':
                    $flush();
                    $rows = [];
                    foreach ($child->getElementsByTagName('tr') as $tr) {
                        $cells = [];
                        foreach ($tr->childNodes as $cell) {
                            if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                                $cells[] = \core_text::substr(self::squash($cell->textContent), 0, 300);
                            }
                        }
                        if ($cells) {
                            $rows[] = array_slice($cells, 0, 8);
                        }
                        if (count($rows) >= 40) {
                            break;
                        }
                    }
                    if ($rows) {
                        $blocks[] = ['type' => 'table', 'rows' => $rows];
                    }
                    break;
                case 'img':
                    $flush();
                    self::image($child, $blocks);
                    break;
                case 'video':
                case 'audio':
                case 'iframe':
                case 'object':
                case 'embed':
                    $flush();
                    $title = trim($child->getAttribute('title') ?: $child->getAttribute('aria-label'));
                    $blocks[] = ['type' => 'media', 'media' => $tag === 'audio' ? 'audio' : 'video',
                        'text' => $title !== '' ? \core_text::substr($title, 0, 200) : ''];
                    break;
                case 'script':
                case 'style':
                case 'noscript':
                case 'template':
                case 'form':
                case 'button':
                case 'input':
                case 'select':
                case 'textarea':
                    break;
                case 'br':
                    $inline .= "\n";
                    break;
                case 'div':
                case 'section':
                case 'article':
                case 'figure':
                case 'aside':
                case 'main':
                case 'header':
                case 'footer':
                case 'details':
                case 'span':
                    if ($tag === 'span' && !self::has_block_children($child)) {
                        $inline .= self::inline_text($child);
                        break;
                    }
                    $flush();
                    self::walk($child, $blocks, $wwwroot);
                    break;
                case 'hr':
                    $flush();
                    break;
                default:
                    if (self::has_block_children($child)) {
                        $flush();
                        self::walk($child, $blocks, $wwwroot);
                    } else {
                        $inline .= self::inline_text($child);
                        self::images($child, $blocks);
                    }
            }
        }
        $flush();
    }

    /**
     * Text of an inline element; images inside are left to {@see images()}.
     *
     * @param \DOMNode $node
     * @return string
     */
    protected static function inline_text(\DOMNode $node): string {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $text .= $child->textContent;
            } else if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, ['script', 'style', 'noscript', 'template', 'img'], true)) {
                    continue;
                }
                $text .= $tag === 'br' ? "\n" : self::inline_text($child);
            }
        }
        return $text;
    }

    /**
     * Add image blocks for images inside an element.
     *
     * @param \DOMElement $node
     * @param array $blocks
     * @return void
     */
    protected static function images(\DOMElement $node, array &$blocks): void {
        foreach ($node->getElementsByTagName('img') as $img) {
            self::image($img, $blocks);
        }
    }

    /**
     * One image as its alt text. The picture itself stays in Moodle: it needs the learner's Moodle session.
     *
     * @param \DOMElement $img
     * @param array $blocks
     * @return void
     */
    protected static function image(\DOMElement $img, array &$blocks): void {
        $alt = self::squash($img->getAttribute('alt'));
        if ($img->getAttribute('role') === 'presentation' || ($alt === '' && $img->hasAttribute('alt'))) {
            return; // Decorative.
        }
        $blocks[] = ['type' => 'image', 'text' => $alt !== '' ? \core_text::substr($alt, 0, 300) :
            get_string('mat_image_noalt', 'local_lmslabs_coach')];
    }

    /**
     * Whether an element holds block-level children.
     *
     * @param \DOMElement $node
     * @return bool
     */
    protected static function has_block_children(\DOMElement $node): bool {
        foreach ($node->childNodes as $child) {
            if (
                $child instanceof \DOMElement && in_array(strtolower($child->tagName), ['p', 'div', 'ul', 'ol', 'table', 'h1',
                    'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'section', 'figure', 'video', 'iframe', 'audio'], true)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Collapse whitespace, keep single line breaks.
     *
     * @param string $text
     * @return string
     */
    protected static function squash(string $text): string {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = preg_replace('/\s*\n\s*/u', "\n", $text);
        return \core_text::substr(trim((string) $text), 0, 4000);
    }

    /**
     * Words in a block.
     *
     * @param array $block
     * @return int
     */
    protected static function words(array $block): int {
        $text = $block['text'] ?? '';
        foreach ($block['items'] ?? [] as $item) {
            $text .= ' ' . (is_array($item) ? implode(' ', $item) : $item);
        }
        foreach ($block['rows'] ?? [] as $row) {
            $text .= ' ' . implode(' ', $row);
        }
        return max(1, count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY)));
    }

    /**
     * Split blocks into parts of about $target words. A heading starts a new part once the current one is a third
     * full, and a book chapter or lesson page always does, so parts follow the course's own structure.
     *
     * @param array $blocks
     * @param int $target
     * @return array [['title' => string, 'blocks' => array]]
     */
    public static function split(array $blocks, int $target): array {
        $parts = [];
        $current = [];
        $words = 0;
        $title = '';
        $close = function () use (&$parts, &$current, &$words, &$title) {
            if ($current) {
                $parts[] = ['title' => $title, 'blocks' => $current];
            }
            $current = [];
            $words = 0;
            $title = '';
        };
        foreach ($blocks as $block) {
            $isheading = $block['type'] === 'heading';
            $w = self::words($block);
            // A new heading, chapter or lesson page starts a new part once this one has some substance, so parts follow
            // the course's own structure without leaving a learner with a string of one-line parts.
            if ($current && $words >= $target / 3 && ($isheading || $words + $w > $target)) {
                $close();
            }
            if ($title === '' && $isheading) {
                $title = $block['text'];
            }
            unset($block['break']);
            $current[] = $block;
            $words += $w;
        }
        $close();
        if (!$parts) {
            $parts[] = ['title' => '', 'blocks' => []];
        }
        foreach ($parts as $i => $part) {
            if ($part['title'] === '') {
                $parts[$i]['title'] = get_string('mat_part', 'local_lmslabs_coach', $i + 1);
            }
        }
        return $parts;
    }
}
