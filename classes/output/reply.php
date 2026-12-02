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

/**
 * Turn a coach reply (markdown from the model) into safe HTML: Moodle's cleaning, then no images, media or
 * frames at all, and links only to this site. Anything else could carry learner data off-site or phish.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reply {
    /**
     * Render.
     *
     * @param string $markdown
     * @param \context $context
     * @return string
     */
    public static function html(string $markdown, \context $context): string {
        $html = format_text($markdown, FORMAT_MARKDOWN, ['context' => $context, 'noclean' => false, 'filter' => false,
            'para' => false]);
        return self::confine($html);
    }

    /**
     * Strip embeds and off-site links from already-cleaned HTML.
     *
     * @param string $html
     * @return string
     */
    public static function confine(string $html): string {
        if (trim($html) === '') {
            return '';
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="lmc-root">' . $html . '</div>', LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);
        $embeds = '//img|//picture|//source|//video|//audio|//iframe|//object|//embed|//svg';
        foreach (iterator_to_array($xpath->query($embeds)) as $node) {
            $node->parentNode->removeChild($node);
        }
        foreach (iterator_to_array($xpath->query('//a')) as $a) {
            $href = trim((string) $a->getAttribute('href'));
            if (self::local($href)) {
                $a->removeAttribute('target');
                continue;
            }
            // Keep the words, drop the link.
            $span = $doc->createElement('span');
            while ($a->firstChild) {
                $span->appendChild($a->firstChild);
            }
            $a->parentNode->replaceChild($span, $a);
        }
        foreach (iterator_to_array($xpath->query('//*[@src or @srcset or @style or @background]')) as $node) {
            foreach (['src', 'srcset', 'style', 'background'] as $attr) {
                $node->removeAttribute($attr);
            }
        }
        $root = $doc->getElementById('lmc-root');
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    /**
     * Is a link on this Moodle site?
     *
     * @param string $href
     * @return bool
     */
    public static function local(string $href): bool {
        global $CFG;
        if ($href === '' || $href[0] === '#') {
            return true;
        }
        $root = rtrim($CFG->wwwroot, '/');
        return strpos($href, $root . '/') === 0 || $href === $root;
    }
}
