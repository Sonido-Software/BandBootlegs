# Claude review rules

Lessons from earlier reviews. The review reads this file on every pass and must not raise a finding a rule here marks as a false positive.

Replies on a thread only settle a finding for that PR; this file is how a lesson carries to the next one. When a finding is rejected for a reason that will recur (a local convention, a known false positive, a deliberate design decision), add a rule here in the same PR as the rejection reply. One-off rejections that only apply to that PR do not belong here.

Format: one bullet per rule. Say what not to flag and why, and link the PR thread that settled it.

## Rules

- Do not suggest running Pint or reformatting PHP. Existing files don't pass Pint and CI doesn't enforce it, so a reformat would bury the real change. Recorded in `.claude/skills/sh/SKILL.md`.
- Do not flag a stored object whose key prefix names a different band than its row's `band_id`. Items moved between bands (`transferTo`) deliberately keep their original key, and objects uploaded before bands keep `users/{id}/` keys. Do flag code that decides ownership or access from that prefix on a saved row. Recorded in `CLAUDE.md` › Architecture.
- Do not flag `public/build` being stale or missing, or ask for it to be committed. It is gitignored; development runs through the Vite dev server and CI builds it before the tests. Recorded in `CLAUDE.md` › Frontend / hot reload.
