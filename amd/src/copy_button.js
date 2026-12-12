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

/**
 * Copy buttons: a button with data-lmc-copy="<id>" copies that element's value to the clipboard and briefly
 * shows the text in data-lmc-copied.
 *
 * @module     local_lmslabs_coach/copy_button
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const SELECTOR = '[data-lmc-copy]';

/**
 * Copy the target's text and confirm on the button.
 *
 * @param {HTMLElement} button
 */
const copy = async(button) => {
    const target = document.getElementById(button.dataset.lmcCopy);
    if (!target || !navigator.clipboard) {
        return;
    }
    await navigator.clipboard.writeText(target.value || target.textContent);
    const label = button.querySelector('.lmc-copy-label');
    if (!label) {
        return;
    }
    const was = label.textContent;
    label.textContent = button.dataset.lmcCopied;
    setTimeout(() => {
        label.textContent = was;
    }, 1800);
};

/**
 * Listen for clicks on copy buttons anywhere on the page.
 */
export const init = () => {
    document.addEventListener('click', (e) => {
        const button = e.target.closest(SELECTOR);
        if (button) {
            e.preventDefault();
            copy(button);
        }
    });
};
