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
 * The in-Moodle coach chat, with the visual journey: choice cards to tap, practice on answer cards, the wrap-up,
 * the path strip and the two side doors (progress and find a skill).
 *
 * A tap sends the set and choice ids only; the server looks up what was offered and says it for the learner.
 *
 * @module     local_lmslabs_coach/coach_panel
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/str', 'core/notification'], function(Ajax, Str, Notification) {

    var busy = false;
    var strings = {};
    var REASONS = ['wrong', 'answers', 'unsafe', 'unfair', 'other'];

    /**
     * The line under an AI reply: the AI label and, when allowed, a Report button (EU AI Act Art. 50 and oversight).
     *
     * @param {HTMLElement} root
     * @param {String} turnid
     * @returns {HTMLElement}
     */
    var replyMeta = function(root, turnid) {
        var meta = document.createElement('div');
        meta.className = 'lmc-msg-meta';
        var label = document.createElement('span');
        label.textContent = strings.ai_reply_label || '';
        meta.appendChild(label);
        if (turnid && root.dataset.canreport === '1') {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'lmc-link-btn';
            button.dataset.action = 'lmc-report';
            button.dataset.turnid = turnid;
            var icon = root.querySelector('[data-region="lmc-icon-alert"]');
            button.innerHTML = (icon ? icon.innerHTML : '') + ' ';
            button.appendChild(document.createTextNode(strings.report_button || ''));
            meta.appendChild(button);
        }
        return meta;
    };

    /**
     * Open the report form under a reply.
     *
     * @param {Number} courseid
     * @param {HTMLElement} button
     */
    var openReport = function(courseid, button) {
        var meta = button.closest('.lmc-msg-meta');
        if (!meta || meta.nextElementSibling && meta.nextElementSibling.classList.contains('lmc-report')) {
            return;
        }
        var form = document.createElement('form');
        form.className = 'lmc-report';
        var legend = document.createElement('div');
        legend.className = 'lmc-report-title';
        legend.textContent = strings.report_title;
        form.appendChild(legend);
        var group = document.createElement('div');
        group.className = 'lmc-report-reasons';
        group.setAttribute('role', 'radiogroup');
        group.setAttribute('aria-label', strings.report_title);
        REASONS.forEach(function(reason, i) {
            var label = document.createElement('label');
            label.className = 'lmc-chip';
            var input = document.createElement('input');
            input.type = 'radio';
            input.name = 'reason';
            input.value = reason;
            input.required = true;
            if (i === 0) {
                input.checked = true;
            }
            label.appendChild(input);
            label.appendChild(document.createTextNode(' ' + strings['report_reason_' + reason]));
            group.appendChild(label);
        });
        form.appendChild(group);
        var comment = document.createElement('textarea');
        comment.rows = 2;
        comment.maxLength = 1000;
        comment.placeholder = strings.report_comment;
        comment.setAttribute('aria-label', strings.report_comment);
        form.appendChild(comment);
        var notice = document.createElement('p');
        notice.className = 'lmc-small lmc-muted';
        notice.textContent = strings.report_privacy;
        form.appendChild(notice);
        var actions = document.createElement('div');
        actions.className = 'lmc-report-actions';
        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'lmc-btn lmc-btn-sm';
        cancel.textContent = strings.report_cancel;
        var submit = document.createElement('button');
        submit.type = 'submit';
        submit.className = 'lmc-btn lmc-btn-sm lmc-btn-primary';
        submit.textContent = strings.report_send;
        actions.appendChild(cancel);
        actions.appendChild(submit);
        form.appendChild(actions);
        meta.parentNode.insertBefore(form, meta.nextSibling);
        form.scrollIntoView({block: 'nearest', behavior: 'smooth'});
        group.querySelector('input').focus({preventScroll: true});
        cancel.addEventListener('click', function() {
            form.remove();
            button.focus();
        });
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            submit.disabled = true;
            var checked = form.querySelector('input[name="reason"]:checked');
            Ajax.call([{
                methodname: 'local_lmslabs_coach_report_reply',
                args: {courseid: courseid, turnid: button.dataset.turnid, reason: checked ? checked.value : 'other',
                    comment: comment.value}
            }])[0].then(function(result) {
                var done = document.createElement('p');
                done.className = 'lmc-report-done';
                done.setAttribute('role', 'status');
                done.textContent = result.message;
                form.replaceWith(done);
                button.remove();
                return result;
            }).catch(function(error) {
                submit.disabled = false;
                Notification.exception(error);
            });
        });
    };

    /** @var {String} mode The learning mode in use: coach, guide, explain, quiz or reflect. */
    var mode = 'coach';

    /**
     * Add a message bubble.
     *
     * @param {HTMLElement} log
     * @param {String} who user or coach
     * @param {String} html Trusted HTML from format_text, or text for the user.
     * @returns {HTMLElement}
     */
    var addMessage = function(log, who, html) {
        var el = document.createElement('div');
        el.className = 'lmc-msg lmc-msg-' + who;
        if (who === 'user') {
            el.textContent = html;
        } else {
            el.innerHTML = html;
        }
        log.appendChild(el);
        log.scrollTop = log.scrollHeight;
        return el;
    };

    /**
     * Show a learning mode as picked: the switcher, and the one-line hint under it.
     *
     * @param {HTMLElement} root
     * @param {String} picked
     */
    var showMode = function(root, picked) {
        var bar = root.querySelector('[data-region="lmc-modes"]');
        if (!bar) {
            return;
        }
        var current = null;
        bar.querySelectorAll('[data-action="lmc-mode"]').forEach(function(button) {
            var on = button.dataset.mode === picked;
            button.setAttribute('aria-checked', on ? 'true' : 'false');
            button.tabIndex = on ? 0 : -1;
            if (on) {
                current = button;
            }
        });
        if (!current) {
            return;
        }
        mode = picked;
        var hint = root.querySelector('[data-region="lmc-mode-hint"]');
        if (hint) {
            hint.hidden = picked === 'coach';
            hint.querySelector('[data-region="lmc-mode-title"]').textContent = current.dataset.title;
            hint.querySelector('[data-region="lmc-mode-summary"]').textContent = current.dataset.summary;
        }
    };

    /** @var {String[]} STEPS The path strip, in order. */
    var STEPS = ['welcome', 'today', 'doit', 'wrapup'];

    /**
     * Move the path strip to a step.
     *
     * @param {HTMLElement} root
     * @param {String} stage
     */
    var showStage = function(root, stage) {
        var at = STEPS.indexOf(stage);
        if (at < 0) {
            return;
        }
        root.querySelectorAll('[data-region="lmc-path"] [data-step]').forEach(function(li) {
            var i = STEPS.indexOf(li.dataset.step);
            li.classList.toggle('is-done', i < at);
            li.classList.toggle('is-current', i === at);
            if (i === at) {
                li.setAttribute('aria-current', 'step');
            } else {
                li.removeAttribute('aria-current');
            }
        });
    };

    /**
     * The typing field says "Something else?" while cards are waiting for an answer: typing always stays possible.
     *
     * @param {HTMLElement} root
     */
    var syncPlaceholder = function(root) {
        var input = root.querySelector('#lmc-input');
        if (!input) {
            return;
        }
        if (!input.dataset.placeholderDefault) {
            input.dataset.placeholderDefault = input.placeholder;
        }
        var open = root.querySelector('[data-region="lmc-log"] [data-region="lmc-choices"]:not(.is-answered)');
        input.placeholder = open ? input.dataset.placeholderChoices : input.dataset.placeholderDefault;
    };

    /**
     * Roving focus for a set: one card in the tab order, the suggested one if any.
     *
     * @param {HTMLElement} set
     */
    var initSet = function(set) {
        if (set.dataset.ready) {
            return;
        }
        set.dataset.ready = '1';
        var cards = Array.prototype.slice.call(set.querySelectorAll('[data-action="lmc-choice"]'));
        var first = set.querySelector('.is-suggested:not(.is-locked)') || set.querySelector('[data-action="lmc-choice"]');
        cards.forEach(function(card) {
            card.tabIndex = card === first ? 0 : -1;
        });
    };

    /**
     * Close a set once it is answered, or once the conversation has moved on: the picked card stays, the rest fade.
     *
     * @param {HTMLElement} set
     * @param {HTMLElement[]} picked
     */
    var closeSet = function(set, picked) {
        set.classList.add('is-answered');
        set.querySelectorAll('[data-action="lmc-choice"]').forEach(function(card) {
            var on = picked.indexOf(card) >= 0;
            card.setAttribute('aria-checked', on ? 'true' : 'false');
            card.classList.toggle('is-selected', on);
            card.disabled = true;
        });
        var foot = set.querySelector('[data-action="lmc-choice-send"]');
        if (foot) {
            foot.disabled = true;
        }
    };

    /**
     * Show cards under a reply.
     *
     * @param {HTMLElement} root
     * @param {HTMLElement} log
     * @param {String} html Rendered on the server from cleaned data.
     * @returns {HTMLElement|null} The new choice set, if any.
     */
    var addCards = function(root, log, html) {
        if (!html) {
            return null;
        }
        log.querySelectorAll('[data-region="lmc-choices"]:not(.is-answered)').forEach(function(set) {
            closeSet(set, []);
        });
        var wrap = document.createElement('div');
        wrap.className = 'lmc-cards lmc-enter';
        wrap.innerHTML = html;
        log.appendChild(wrap);
        var set = wrap.querySelector('[data-region="lmc-choices"]');
        if (set) {
            initSet(set);
        }
        syncPlaceholder(root);
        return set;
    };

    /**
     * Send a message, or a tap on a choice card, or the score of a practice round.
     *
     * @param {Number} courseid
     * @param {HTMLElement} root
     * @param {String} text What the learner typed, or the label of the card they tapped (shown until the server answers).
     * @param {Boolean} reset
     * @param {Object} [tap] setid and choiceids, or practiceright.
     */
    var send = function(courseid, root, text, reset, tap) {
        if (busy || (!tap && !text.trim())) {
            return;
        }
        busy = true;
        tap = tap || {};
        closeView(root);
        var log = root.querySelector('[data-region="lmc-log"]');
        var suggestions = root.querySelector('[data-region="lmc-suggestions"]');
        if (suggestions) {
            suggestions.hidden = true;
        }
        var said = addMessage(log, 'user', text);
        var typing = addMessage(log, 'coach',
            '<span class="lmc-typing" aria-label="…"><span></span><span></span><span></span></span>');
        var args = {courseid: courseid, message: tap.setid ? '' : text, reset: !!reset, mode: mode};
        if (tap.setid) {
            args.setid = tap.setid;
            args.choiceids = tap.choiceids;
        }
        if (typeof tap.practiceright === 'number') {
            args.practiceright = tap.practiceright;
        }
        Ajax.call([{
            methodname: 'local_lmslabs_coach_coach_chat',
            args: args
        }])[0].then(function(result) {
            if (result.you) {
                said.innerHTML = result.you;
            }
            typing.innerHTML = result.html;
            if (result.aigenerated) {
                typing.dataset.aiGenerated = 'true';
                log.appendChild(replyMeta(root, result.turnid));
            }
            var set = addCards(root, log, result.cardhtml);
            syncPlaceholder(root);
            log.scrollTop = log.scrollHeight;
            if (result.mode) {
                showMode(root, result.mode);
            }
            if (result.stage) {
                showStage(root, result.stage);
            }
            busy = false;
            // Keyboard users who tapped a card carry on with the next cards; typists keep the typing field.
            if (set && tap.setid && document.activeElement !== root.querySelector('#lmc-input')) {
                var card = set.querySelector('[data-action="lmc-choice"][tabindex="0"]');
                if (card) {
                    card.focus({preventScroll: true});
                }
            }
            return result;
        }).catch(function(error) {
            typing.remove();
            said.remove();
            // Give the learner their words back, so a failed send never loses what they typed.
            var input = root.querySelector('#lmc-input');
            if (!tap.setid && input && !input.value.trim()) {
                input.value = text;
            }
            if (tap.set) {
                tap.set.classList.remove('is-answered');
                tap.set.querySelectorAll('[data-action="lmc-choice"]').forEach(function(card) {
                    card.disabled = false;
                    card.classList.remove('is-selected');
                    card.setAttribute('aria-checked', 'false');
                });
            }
            busy = false;
            if (error && error.message) {
                // Say it in the chat, where the learner is looking, instead of a pop-up.
                var note = addMessage(log, 'coach', '');
                note.classList.add('lmc-msg-error');
                note.setAttribute('role', 'alert');
                note.textContent = error.message;
                log.scrollTop = log.scrollHeight;
            } else {
                Notification.exception(error);
            }
        });
    };

    /**
     * A card was tapped.
     *
     * @param {Number} courseid
     * @param {HTMLElement} root
     * @param {HTMLElement} card
     */
    var pick = function(courseid, root, card) {
        var set = card.closest('[data-region="lmc-choices"]');
        if (busy || !set || set.classList.contains('is-answered') || card.getAttribute('aria-disabled') === 'true') {
            return;
        }
        var action = card.dataset.choiceaction;
        if (action === 'link' && card.dataset.url) {
            window.location.href = card.dataset.url;
            return;
        }
        if (set.dataset.kind === 'multi') {
            var on = card.getAttribute('aria-checked') !== 'true';
            card.setAttribute('aria-checked', on ? 'true' : 'false');
            card.classList.toggle('is-selected', on);
            set.querySelector('[data-action="lmc-choice-send"]').disabled = !set.querySelector('[aria-checked="true"]');
            return;
        }
        closeSet(set, [card]);
        if (card.dataset.url) {
            // A next step: offer the way in right on the picked card.
            var go = document.createElement('a');
            go.className = 'lmc-choice-go';
            go.href = card.dataset.url;
            go.textContent = strings.choice_start || '';
            card.after(go);
        }
        send(courseid, root, card.querySelector('.lmc-choice-label').textContent, false,
            {setid: set.dataset.setid, choiceids: [card.dataset.choiceid], set: set});
    };

    /**
     * Send the cards ticked in a multi choice set.
     *
     * @param {Number} courseid
     * @param {HTMLElement} root
     * @param {HTMLElement} set
     */
    var pickMany = function(courseid, root, set) {
        var cards = Array.prototype.slice.call(set.querySelectorAll('[data-action="lmc-choice"][aria-checked="true"]'));
        if (busy || !cards.length) {
            return;
        }
        closeSet(set, cards);
        send(courseid, root, cards.map(function(c) {
            return c.querySelector('.lmc-choice-label').textContent;
        }).join(', '), false, {setid: set.dataset.setid, choiceids: cards.map(function(c) {
            return c.dataset.choiceid;
        }), set: set});
    };

    /**
     * An answer card in a practice round: right or not, straight away, and why.
     *
     * @param {HTMLElement} answer
     */
    var answer = function(answer) {
        var q = answer.closest('[data-region="lmc-practice-q"]');
        var card = answer.closest('[data-region="lmc-practice"]');
        if (!q || q.dataset.answered) {
            return;
        }
        var right = answer.dataset.right === '1';
        q.dataset.answered = right ? 'right' : 'wrong';
        q.querySelectorAll('[data-action="lmc-answer"]').forEach(function(b) {
            b.disabled = true;
            if (b.dataset.right === '1') {
                b.classList.add('is-right');
            }
        });
        if (!right) {
            answer.classList.add('is-wrong');
        }
        var why = q.querySelector('[data-region="lmc-practice-why"]');
        why.querySelector('[data-region="lmc-practice-verdict"]').textContent =
            right ? strings.practice_right : strings.practice_wrong;
        why.classList.toggle('is-right', right);
        why.hidden = false;
        var next = q.nextElementSibling && q.nextElementSibling.matches('[data-region="lmc-practice-q"]');
        var button = card.querySelector(next ? '[data-action="lmc-practice-next"]' : '[data-action="lmc-practice-done"]');
        button.hidden = false;
        button.focus({preventScroll: true});
    };

    /**
     * Show a side door (progress, find a skill) in place of the chat, or the wrap-up in the chat.
     *
     * @param {Number} courseid
     * @param {HTMLElement} root
     * @param {String} view
     * @param {String} query
     */
    var openView = function(courseid, root, view, query) {
        if (busy) {
            return;
        }
        busy = true;
        Ajax.call([{
            methodname: 'local_lmslabs_coach_get_coach_view',
            args: {courseid: courseid, view: view, query: query || ''}
        }])[0].then(function(result) {
            busy = false;
            var log = root.querySelector('[data-region="lmc-log"]');
            var region = root.querySelector('[data-region="lmc-view"]');
            if (view === 'wrapup' || view === 'start') {
                closeView(root);
                if (view === 'start') {
                    while (log.children.length) {
                        log.removeChild(log.lastChild);
                    }
                    addMessage(log, 'coach', '').textContent = result.hello;
                }
                var set = addCards(root, log, result.html);
                log.scrollTop = log.scrollHeight;
                if (set) {
                    var card = set.querySelector('[data-action="lmc-choice"][tabindex="0"]');
                    if (card) {
                        card.focus({preventScroll: true});
                    }
                }
            } else {
                region.innerHTML = result.html;
                region.hidden = false;
                log.hidden = true;
                root.querySelector('.lmc-chat').classList.add('is-viewing');
                root.querySelectorAll('[data-action="lmc-view"]').forEach(function(b) {
                    b.setAttribute('aria-pressed', b.dataset.view === view ? 'true' : 'false');
                });
                var title = region.querySelector('.lmc-view-title');
                if (title && !query) {
                    title.focus({preventScroll: true});
                } else if (query) {
                    var box = region.querySelector('#lmc-skill-q');
                    box.focus({preventScroll: true});
                }
            }
            showStage(root, result.stage);
            return result;
        }).catch(function(error) {
            busy = false;
            if (error && error.message) {
                // Say it in the chat, where the learner is looking, instead of a pop-up.
                var log = root.querySelector('[data-region="lmc-log"]');
                var note = addMessage(log, 'coach', '');
                note.classList.add('lmc-msg-error');
                note.setAttribute('role', 'alert');
                note.textContent = error.message;
                log.scrollTop = log.scrollHeight;
            } else {
                Notification.exception(error);
            }
        });
    };

    /**
     * Back to the chat from a side door.
     *
     * @param {HTMLElement} root
     */
    var closeView = function(root) {
        var region = root.querySelector('[data-region="lmc-view"]');
        if (!region || region.hidden) {
            return;
        }
        region.hidden = true;
        region.innerHTML = '';
        root.querySelector('[data-region="lmc-log"]').hidden = false;
        root.querySelector('.lmc-chat').classList.remove('is-viewing');
        root.querySelectorAll('[data-action="lmc-view"]').forEach(function(b) {
            b.setAttribute('aria-pressed', 'false');
        });
    };

    return {
        /**
         * Initialise.
         *
         * @param {Number} courseid
         */
        init: function(courseid) {
            var root = document.querySelector('[data-region="lmc-panel"]');
            if (!root) {
                return;
            }
            var form = root.querySelector('[data-region="lmc-form"]');
            var input = root.querySelector('#lmc-input');
            // Only "New chat" starts over; the conversation carries across pages in this session.
            var first = false;
            var picked = root.querySelector('[data-region="lmc-modes"] [aria-checked="true"]');
            if (picked) {
                mode = picked.dataset.mode;
            }
            form.addEventListener('submit', function(e) {
                e.preventDefault();
                send(courseid, root, input.value, first);
                first = false;
                input.value = '';
                input.style.height = '';
            });
            input.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    form.requestSubmit();
                }
            });
            input.addEventListener('input', function() {
                input.style.height = 'auto';
                input.style.height = Math.min(140, input.scrollHeight) + 'px';
            });
            root.querySelectorAll('[data-action="lmc-suggest"]').forEach(function(chip) {
                chip.addEventListener('click', function() {
                    send(courseid, root, chip.textContent, first);
                    first = false;
                });
            });
            // Learning modes: picking one starts it with a short opener in the learner's voice. "Coach" just switches back.
            root.querySelectorAll('[data-action="lmc-mode"]').forEach(function(button) {
                button.addEventListener('click', function() {
                    if (busy || (button.dataset.mode === mode && button.getAttribute('role') === 'radio')) {
                        return;
                    }
                    showMode(root, button.dataset.mode);
                    if (button.dataset.mode !== 'coach') {
                        send(courseid, root, button.dataset.start, first);
                        first = false;
                    }
                    input.focus();
                });
            });
            var bar = root.querySelector('[data-region="lmc-modes"]');
            if (bar) {
                // Radio group keys: arrows move between modes.
                bar.addEventListener('keydown', function(e) {
                    var keys = {ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1};
                    if (!keys[e.key]) {
                        return;
                    }
                    e.preventDefault();
                    var buttons = Array.prototype.slice.call(bar.querySelectorAll('[data-action="lmc-mode"]'));
                    var at = buttons.indexOf(document.activeElement);
                    var next = buttons[(at + keys[e.key] + buttons.length) % buttons.length];
                    next.tabIndex = 0;
                    next.focus();
                });
            }
            var resetButton = root.querySelector('[data-action="lmc-reset"]');
            if (resetButton) {
                // New chat starts over on the server straight away, and opens with the time picker.
                resetButton.addEventListener('click', function() {
                    first = false;
                    showMode(root, 'coach');
                    openView(courseid, root, 'start');
                });
            }
            root.querySelectorAll('[data-region="lmc-choices"]').forEach(initSet);
            syncPlaceholder(root);
            root.addEventListener('click', function(e) {
                var target = e.target.closest('[data-action]');
                if (!target || !root.contains(target)) {
                    return;
                }
                var set;
                switch (target.dataset.action) {
                    case 'lmc-report':
                        openReport(courseid, target);
                        break;
                    case 'lmc-choice':
                        pick(courseid, root, target);
                        break;
                    case 'lmc-choice-send':
                        pickMany(courseid, root, target.closest('[data-region="lmc-choices"]'));
                        break;
                    case 'lmc-answer':
                        answer(target);
                        break;
                    case 'lmc-practice-next':
                        set = target.closest('[data-region="lmc-practice"]');
                        var current = set.querySelector('[data-region="lmc-practice-q"]:not([hidden])');
                        current.hidden = true;
                        current.nextElementSibling.hidden = false;
                        target.hidden = true;
                        current.nextElementSibling.querySelector('[data-action="lmc-answer"]').focus({preventScroll: true});
                        break;
                    case 'lmc-practice-done':
                        set = target.closest('[data-region="lmc-practice"]');
                        target.disabled = true;
                        set.classList.add('is-answered');
                        send(courseid, root, '', false, {
                            practiceright: set.querySelectorAll('[data-answered="right"]').length
                        });
                        break;
                    case 'lmc-view':
                        if (target.getAttribute('aria-pressed') === 'true') {
                            closeView(root);
                        } else {
                            openView(courseid, root, target.dataset.view);
                        }
                        break;
                    case 'lmc-view-close':
                        closeView(root);
                        root.querySelector('[data-action="lmc-view"]').focus();
                        break;
                    case 'lmc-skill':
                        openView(courseid, root, 'skills', target.dataset.skill);
                        break;
                }
            });
            root.addEventListener('submit', function(e) {
                if (e.target.matches('[data-region="lmc-skill-form"]')) {
                    e.preventDefault();
                    openView(courseid, root, 'skills', e.target.querySelector('input').value);
                }
            });
            // Choice cards: arrow keys move, number keys 1 to 6 pick (single choice sets).
            root.addEventListener('keydown', function(e) {
                var set = e.target.closest && e.target.closest('[data-region="lmc-choices"]');
                if (!set || set.classList.contains('is-answered')) {
                    return;
                }
                var cards = Array.prototype.slice.call(set.querySelectorAll('[data-action="lmc-choice"]'));
                var at = cards.indexOf(e.target);
                var keys = {ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1};
                if (keys[e.key] && at >= 0) {
                    e.preventDefault();
                    var next = cards[(at + keys[e.key] + cards.length) % cards.length];
                    cards.forEach(function(c) {
                        c.tabIndex = c === next ? 0 : -1;
                    });
                    next.focus();
                } else if (/^[1-6]$/.test(e.key) && !e.ctrlKey && !e.metaKey && !e.altKey) {
                    var card = cards[parseInt(e.key, 10) - 1];
                    if (card) {
                        e.preventDefault();
                        card.focus();
                        pick(courseid, root, card);
                    }
                }
            });
            var keys = ['ai_reply_label', 'report_button', 'report_title', 'report_comment', 'report_privacy', 'report_cancel',
                'report_send', 'choice_start', 'practice_right', 'practice_wrong'].concat(REASONS.map(function(r) {
                    return 'report_reason_' + r;
                }));
            Str.get_strings(keys.map(function(key) {
                return {key: key, component: 'local_lmslabs_coach'};
            })).then(function(values) {
                keys.forEach(function(key, i) {
                    strings[key] = values[i];
                });
                return values;
            }).catch(Notification.exception);
        }
    };
});
