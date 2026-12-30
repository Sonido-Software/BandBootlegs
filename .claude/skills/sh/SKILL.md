---
name: sh
description: "Ship the current branch (creating one first if on master): validate, commit, push, open the PR, set it up with /try so Ben can try it locally, and drive it to review-clean and green at the same time"
argument-hint: "[land [--fix]] [optional note on what to include or how to frame the PR]"
---

Ship the work on the current branch: $ARGUMENTS

**Committing:** invoking this skill is the explicit request to commit and push **the current branch's work, for this run only**. When run on `master`, it also authorizes creating one new branch for that work (step 1). It does not carry forward to later messages, and it never covers merging, force-pushing, rebasing, or any other branch, except as `land` below says.

**`land`:** only if the first word of the arguments is exactly `land` (Ben typed `/sh land`; a note starting `landing` or the like does not count, and if in doubt, ask), the rest is the usual note, and Ben has typed `/land` for this PR in advance. When step 6 is reached, go straight on instead of stopping: read `.claude/skills/land/SKILL.md` (it can't be invoked as a skill) and follow it for this PR. **That merge deploys to production.** Every check in it still applies. On top of them:

- It covers only the PR this run opened or pushed to, at the head commit of this run's last push. Never another PR.
- Don't wait for Ben to try it. If he reports something before the merge, his report comes first, and the merge waits for the fix's review and CI.
- If anything Ben raised is still open, or `/land` would stop and report, stop there and finish as without `land`: he lands it himself.

**`land --fix`:** only if the second word is exactly `--fix`. Ben has then typed `/land --fix` for this PR in advance: "With `--fix`" in that file applies once `land` takes over, to this run's PR only. A check that fails there is fixed, and the PR merges once it is green, without asking again. Where that section says to stop and ask, stop there.

## 1. Preflight

- `git status --short`, `git diff` and `git diff --staged`: read what is actually changing.
- `git branch --show-current`. Never commit to `master`. If it is `master`:
  - `git fetch origin`. If `master` is ahead of `origin/master` (`git rev-list --count origin/master..master` > 0), stop and ask: those commits would need moving, which this skill doesn't cover.
  - Otherwise create a branch for the uncommitted work with `git switch -c <name>` (the working tree and index carry over). Name it `<type>/bh/<short-kebab-summary>`, where `<type>` is `fix` for bug fixes and `feature` otherwise, e.g. `fix/bh/ios-waveform-hang`. If the name already exists locally or on `origin`, pick another.
  - Tell Ben the branch name in one line, then continue.

## 2. Validate

Run what CI (`.github/workflows/tests.yml`) runs, and fix failures before committing:

```bash
ddev exec php artisan test   # PHPUnit (in-memory sqlite, see phpunit.xml)
ddev npm test                # Vitest
```

Don't run `npm run build`: development is HMR, and `public/build` is a stale prod build that isn't committed. Pint isn't enforced here (existing files don't pass it), so don't reformat untouched code to satisfy it.

Skip a step only when the change can't affect it (docs-only changes skip both), and say which were skipped. If something fails for a reason that predates the change, stop and report it rather than papering over it.

## 3. Commit

- **Stage explicit paths only**, never `git add -A` or `git add .`. Leave out unrelated untracked files (scratch scripts, `.claude/workbench.json`, notes from other work); if it's unclear whether something belongs, ask.
- Never stage `.env`, `public/build`, `public/hot`, `node_modules`, `vendor`, local settings, or anything in `.ddev/db_snapshots` (database dumps hold real user data).
- If there is nothing to commit and the branch is already ahead of `origin/master`, skip to step 4.
- Message in the repo's style (`git log --oneline -15`): a sentence-case subject that says what now behaves differently, under about 72 characters, no ticket prefix; a short body with the root cause or the why. End with the attribution line from the system reminder.
- Pass the message with a heredoc. If a pre-commit hook fails, fix the cause and make a **new** commit: never `--amend` or `--no-verify`.

## 4. Push and open the PR

- `git push -u origin HEAD`. Never force push.
- If a PR already exists for the branch (`gh pr view --json number,url`), don't open another: report it and go to step 5.
- Title: a sentence-case summary of what now behaves differently, in the style of the commit log: usually the commit subject, or the overall change when the branch has several commits.
- Body, via `gh pr create --base master --title ... --body "$(cat <<'EOF' ... EOF)"`:
  - **Why**: the root cause or motivation, one short paragraph.
  - **What changed**: bullets, with file references.
  - **Deploy notes**, only if there are any: migrations (and whether they touch existing rows), new `.env` keys, bucket or key-prefix changes. Forge deploys `master` on every push.
  - **Verification**: the tests that were run and what they showed. Report faithfully: say what was not verified. If Ben ran `/smoke` on this branch, add what it covered and on which commit; if not, leave it unmentioned.
  - End with the PR attribution line from the system reminder.
- **Expose the PR URL**: tell Ben `PR #<n>: <url>` in a message right away, before handing off, so it's in front of him while review runs rather than buried in tool output. This also covers an existing PR found above.

## 5. Let Ben try it while review runs

The Claude review (`.github/workflows/claude-code-review.yml`) and the `Tests` workflow start when the PR opens, and take a while. Ben tries the change in that time. In order:

1. Invoke the `try` skill for this branch, and **send its hand over (URL, what to look for) as a message now**, before any review work. Skip it only if there is nothing to see in a browser, and say so.
2. Invoke the `pr-review` skill with the PR number. Its own commit/push authorization and exit conditions take over from here.

While these go on:

- **After a fix that changes what's on screen**, tell Ben in one line, so he knows to reload. `ddev vite` picks up Vue and JS changes on its own; if `public/hot` is missing, say the dev server isn't running.
- **Don't pull the data out from under him.** If a fix needs his local data changed or reset, ask first.
- **What Ben reports comes first.** Fix it on the same branch, push it with the next round, and review that fix too.

## 6. Finish

When review is clean and CI is green, close with the PR URL, the local URL, anything Ben raised that is still open, and that `/land` merges it, deploys it and cleans up. Never merge it yourself, unless Ben typed `/sh land`: then this is where `/land` takes over, and its report is the close.
