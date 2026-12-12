# LMS Labs Completion Coach Changelog

## 0.5.6 - 2026-12-12

Moodle Marketplace review fixes (MMRT-367).

- The About page opens without errors when developer debugging is on, with or without a course (the page context is now set before any text is formatted).
- Resume points, time on task, streaks and book chapters read are read through Moodle's log manager instead of querying the log table, so they keep working when the standard log store is replaced (for example by the external database store), and are skipped cleanly when no readable store is enabled.
- The nudge run is much lighter on big sites: courses are handled in batches, and every lookup (completions, grades, visits, open quiz attempts, finished activities, due dates with user and group overrides and extensions, submissions, booked check-ins) is loaded once per batch instead of once per learner or activity. Results are unchanged.
- Page markup moved into Mustache templates: the shared building blocks (cards, rows, hero, tiles, pills, badges, switches, selects, dropdowns) and every page (About, AI Act, Use your own AI, My coach settings, Reports, Coach log, Question links, Compliance, Setup check, Bring your own AI, Cohort view, Help levels, Learn with AI) plus the AI Act card on the settings page. Inline styles on these pages moved to the stylesheet. The copy button's inline JavaScript is now an AMD module.
- Reports load users, resolvers and courses once instead of once per row.
- GitHub Actions run Moodle's plugin checks on every push to the release repository.
- README: what data leaves the site, to whom, and how to get an LMS Labs account.

## 0.5.5 (2026-12-07)

- Training Pathways facts and deadlines keep working with Training Pathways 1.1.1 and later, which renamed its database tables. Older Training Pathways versions keep working too. Nothing to do after upgrading.

## 0.5.4 (2026-12-07)

- Store release of the 0.5.3 work. The four OAuth endpoints now carry the release pipeline's login-free marker, so the store build passes its checks. No functional changes.

## 0.5.3 (2026-12-02)

- Connect to LMS Labs: a new card on the setup check page unlocks Completion Coach for the site with LMS Labs credits (once, after you confirm the price), then connects it to the LMS Labs coach services at lms-labs.com/coach. Connecting sets the plan key, the "Use your own AI" connector address and the nudge service address and secret. The plan key renews itself each day it is within 30 days of expiry, while the unlock stands.
- The AI credits gateway and usage reporting now default to lms-labs.com/coach. Sites still on the old coach.lms-labs.com defaults move on upgrade; custom addresses are left alone.
- New settings: LMS Labs Site ID and API key (only needed without LMS Labs Central Config), and an optional nudge service token.
- Bring your own AI: the page now offers the one yearly subscription LMS Labs sells for this plugin (US$500 a year), instead of the old Starter/Pro/RTO/Enterprise tiers, which were never put on sale. A key from it gives Pro features for up to 250 active learners.
- Security: saved chat history and the trainer's reported-reply view now show stored AI replies through the same filter as live replies, so an injected image or off-site link can't load when a page is reopened.
- Fixes from the Moodle 5.3 live test: learners who never visited show "Never visited" instead of "Inactive ($a) days"; "your plan doesn't include" messages name the feature in words; the assessor log shows a notice instead of an error on plans without it; course menu links appear only where the plan (or pilot course) allows; "1 attempt" is singular; the pilot-course check is hidden on paid plans.
- Marked stable.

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
