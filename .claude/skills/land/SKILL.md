---
name: land
description: "Merge a reviewed PR to master, which deploys it to production through Forge, then clean up its branch. Only Ben starts this, directly or by typing `/sh land`."
argument-hint: "[--fix] [PR number or branch, omit for the current branch]"
disable-model-invocation: true
---

Merge and clean up: $ARGUMENTS

**A merge to `master` deploys to production.** Forge's push-to-deploy webhooks
on the repo deploy `bandbootlegs.com` on every push to `master`, and CI doesn't
gate that. Ben typing this command, or `/sh land` (which runs it once review is
clean and CI is green), is the go-ahead for this one PR. It never covers another
PR, a force push, or merging past a failed check.

There is no `no-deploy` here: `[skip ci]` skips GitHub Actions, not Forge's
webhook. If Ben asks to merge without deploying, say so and stop.

## With `--fix`

Only when Ben typed `--fix` right before or after the PR, or typed `/sh land --fix`. Without it, a
failed check stops the run as step 2 says. It adds this to the go-ahead: fix what fails in
CI, commit and push that to the PR's branch, and merge once everything is green, without
asking again. It covers this one PR. **That merge deploys to production**.

When a check fails, or fails again:

1. Read the failed job's log (`gh run view <run id> --log-failed`). If it looks unrelated to
   the change, rerun it once (`gh run rerun <run id> --failed`).
2. Fix the cause in the checkout of the PR's branch, run the failed tests there, commit only that fix, and push.
   A failed `Claude review score` is fixed by `/pr-review` steps 4 to 6.
3. Request a review of the new head (`@claude review`), and handle its findings the same
   way. Wait for it and CI with Monitor, then do step 2 below again.

Stop and ask, leaving the PR unmerged, when:

- three rounds of fixes haven't made it green;
- the check fails on `master` too, or because of a secret or an outside service;
- the fix would change what the PR does, or needs a decision;
- the only way to green is to skip, delete or loosen a test, or to change a CI workflow;
- the head has a commit that you didn't push during this run.

Everything else that makes step 2 stop still does: a rejected finding, a conflict, a
manual step not done, something not verified. `--fix` is about failures, not open questions.
In the report, list each fix with its commit, since nobody approved those before the merge.

## 1. Find the PR

With nothing given, use the current branch (`gh pr view --json number`). If that
doesn't settle on exactly one PR, ask.

If it is already merged, skip to step 4.

## 2. Check it is ready

```bash
gh pr view <n> --json state,isDraft,mergeable,baseRefName,headRefName,headRefOid,title,url
gh pr checks <n> --json name,bucket
git status --short
git rev-parse HEAD
```

Stop and report, without merging, if any of these is true:

- it is a draft, has conflicts, or its base isn't `master`;
- a check failed or is still running, or there are no checks for the head
  commit (a skipped check is fine);
- there is no successful `Claude review score` status for the head commit
  (`gh api repos/{owner}/{repo}/commits/<headRefOid>/status --jq '.statuses[] | select(.context == "Claude review score") | .state'`).
  The review skips PRs that edit its own workflow, so such a PR has none: say
  so, and merge only if Ben confirms;
- a review thread is unresolved:

  ```bash
  gh api graphql -f query='query($o:String!,$r:String!,$n:Int!){repository(owner:$o,name:$r){pullRequest(number:$n){reviewThreads(first:100){nodes{isResolved path comments(first:1){nodes{body}}}}}}}' \
    -f o=Sonido-Software -f r=BandBootlegs -F n=<n> \
    --jq '[.data.repository.pullRequest.reviewThreads.nodes[] | select(.isResolved | not)] | length'
  ```

- the PR's branch is checked out here with uncommitted changes to tracked
  files, or its HEAD isn't the PR's `headRefOid`. Ben may have asked for a
  change while trying it that was never pushed.

Name, in one line before merging, anything the deploy does beyond code:
migrations (`git diff --name-only --diff-filter=A origin/master...<headRefOid> -- database/migrations`),
new `.env` keys (`.env.example` changes), and bucket or key-prefix changes. A new
`.env` key must be set on Forge before the merge, or the deploy runs without it:
ask Ben whether it is.

## 3. Merge

Run this as one command, so the merge can't start unless CI passed:

```bash
[ "$(gh pr checks <n> --json bucket --jq 'length > 0 and all(.[]; .bucket == "pass" or .bucket == "skipping")')" = true ] \
  && gh pr merge <n> --merge --match-head-commit <headRefOid> \
  || echo "Not merged"
```

Never run `gh pr merge` without that check in front of it, and never with
`--admin` or `--auto`. Failed, cancelled, running or missing checks all stop it.
Always a merge commit. `--match-head-commit` refuses if someone pushed after the
checks above.

**Stacked PRs** (a base other than `master` was found in step 2): merge from the
bottom, one at a time, each through steps 2 and 3. After each merge, retarget the
next PR to `master` (`gh pr edit <next> --base master`), wait for its checks on
the new base, and start again at step 2.

## 4. Clean up

Stop anything this session still has running for the PR (a CI watch). Then, in
the main checkout:

```bash
git switch master
git fetch origin && git merge --ff-only origin/master
git branch -d <branch>                 # -d, not -D: refuses if anything is unmerged
git push origin --delete <branch>      # unless GitHub already deleted it
```

If `git switch` refuses because of local changes, or `git branch -d` refuses,
report why. Never force either.

If `/try` added records or objects for this project, list them and offer to
remove them by id. Don't remove them unless asked.

## 5. Report

Report the PR link, the merge commit, and what was cleaned up, then stop. Say it
is deploying through Forge, not that it is live: the sandbox can't see Forge's
deploy log. If the PR has migrations or deploy notes, repeat them so Ben can
check the deploy on Forge. Don't watch production or revert anything unless Ben
asks.
