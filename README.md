# LMS Labs Completion Coach

A coach that knows where each learner is in their Moodle course and steers them to completion without doing the work for them.

## Description

LMS Labs Completion Coach (local_lmslabs_coach) gives every learner a personal coach for their Moodle courses. Learners ask "what's next?" in Moodle or in the AI app they already use, and get their real progress, their real due dates and one clear next step. When they get something wrong, a graded help ladder guides them without ever giving away an answer to a quiz they can still attempt.

Trainers choose how much help the coach gives on each activity, and see who is at risk and why, which questions most learners get wrong, and what is waiting to be marked. Managers see team compliance, and assessors get a log of the support each learner received.

## Features

- Learner progress, due dates and next steps drawn from the real course, in Moodle and in Claude or ChatGPT.
- A help ladder that never gives away quiz answers while an attempt is still open.
- Per-activity help levels set by the trainer on one page.
- Course material shown in the chat, split into parts and presented the way each learner prefers.
- At-risk learners, hardest questions and marking queues for trainers, and compliance views for managers.
- Bring your own AI: with a yearly licence, the site uses its own AI key or the Moodle AI subsystem instead of LMS Labs credits.

## Requirements

- Moodle 4.1 to 5.3.
- LMS Labs AI credits, or a Bring your own AI licence.

## Data that leaves your site

Nothing leaves the site until an administrator connects it to LMS Labs. The free pilot (Coach page, progress, due dates, next steps and help levels) works without any outside service.

Once connected:

- **LMS Labs (lms-labs.com)**: the Site ID, API key, site address, name, accent colour and time zone when the site is connected and when the plan key renews; once a day, the number of active learners this month, the Moodle and plugin versions, and (with a Bring your own AI licence) its licence check. With nudges on, the learner's Moodle user id and the event type, course and activity, so the nudge service can send reminders. No names, email addresses or messages are sent.
- **Anthropic's Claude** (through the LMS Labs AI gateway, your own AI key, or Moodle's AI subsystem): when a learner chats with the in-Moodle coach, what they wrote and their course snapshot (progress, grades, due dates and quiz results in that course), to write the reply. Conversations are kept only in the learner's session.
- **The learner's own AI app (Claude or ChatGPT)**, only if the learner connects it on "Use your own AI": that learner's course snapshot and the course material they ask about, read through the Completion Coach connector under their own sign-in. Learners can disconnect at any time.

Every outside service is declared in Moodle's privacy API (Site administration > Users > Privacy and policies > Plugin privacy registry).

## Getting an LMS Labs account

The AI chat, nudges, trainer insights and plans beyond the free pilot need an LMS Labs account. Request one on https://lms-labs.com with "Get Free Credits" (500 free trial credits; the LMS Labs team reviews each request), or email support@lmshostingservices.com. You receive a Site ID and API key for your Moodle site. Enter them in Site administration > Plugins > Local plugins > LMS Labs Completion Coach (or once in the free LMS Labs Central Config plugin), then press "Connect to LMS Labs" on the setup check page. The AI chat uses LMS Labs credits, or your own AI key with a Bring your own AI licence.

## Installation

1. Unzip the plugin into the local/lmslabs_coach folder of your Moodle site, or install the ZIP from Site administration > Plugins > Install plugins.
2. Visit Site administration > Notifications to complete the installation.
3. Open Site administration > Plugins > Local plugins > LMS Labs Completion Coach to finish setup.

## Licence

GNU GPL v3 or later.
