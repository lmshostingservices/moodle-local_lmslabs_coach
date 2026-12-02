# LMS Labs Completion Coach Changelog

## 0.5.2 (2026-11-28)

- Bring your own AI licences are now checked with the LMS Labs production signing key, against the licence server at https://lms-labs.com/licence. Sites still on the old default address move to the new one on upgrade; a custom address is left alone.
- Passes Moodle's own plugin checks (Grunt): the stylesheet follows Moodle's style rules and its icons are served from the plugin's pix folder instead of inline data URLs. The chat panel JavaScript is rebuilt with Moodle's build settings.
- Fix: if the progress or skill view could not load, the coach now says so in the chat instead of failing silently.
- Release packaging: the plugin now ships its GPL v3 LICENSE file, and the admin setup check page moved to setupcheck.php (same page, same menu link).

## 0.5.1 (2026-11-27)

- Bring your own AI: a yearly Stripe subscription lets the site use its own AI key or the Moodle AI subsystem instead of LMS Labs credits, with a 14-day grace period if a renewal is late.
- Fixes from go-live testing on Moodle 4.5, 5.2 and 5.3.

## 0.5.0 (2026-11-26)

- Learners can connect the AI app they already use (Claude or ChatGPT) to their courses.
- Course material is shown in the chat, split into parts and presented the way each learner likes to learn.
- Trainers set how much help the coach gives on each activity, on one help levels page.

## 0.4.1 (2026-11-26)

- Go-live fixes from production readiness testing.

## 0.4.0 (2026-11-24)

- Visual, card-based learner journey.

## 0.3.2 (2026-11-24)

- First tagged release.
