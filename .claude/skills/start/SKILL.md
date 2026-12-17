---
name: start
description: "Kick off a project: plan it with Ben, then create its branch to build on. Use when Ben starts a new feature or fix that will become a pull request."
argument-hint: "[what to build or fix]"
---

Start a project: $ARGUMENTS

The lifecycle: `/start` plans it and makes the branch, `/sh` ships it as a PR
(and runs `/try` so Ben can see it locally), and `/land` merges it, which
deploys it, and cleans up.

## 1. Plan

Read the code for the area, and any plan for it in `docs/plans/`, before
proposing anything. Then give Ben a short plan:

- what changes for the user, and what stays the same;
- the parts touched (controllers, services, jobs, policies, Vue pages and
  components) and the tests;
- any migration, and whether it touches existing rows: Forge runs it against
  production's data on deploy;
- anything that changes stored objects or key prefixes in the bucket;
- anything only Ben can decide, as questions.

For a sizeable feature, offer to write the plan to `docs/plans/<name>.md`.

**Wait for his go-ahead.** Create and edit nothing before it.

## 2. Set up

There is one ddev site (`waves.ddev.site`), one Vite server and one local
database, so a project is a branch in the main checkout, not a worktree.

```bash
git status --short                 # must be clean, apart from untracked local files
git branch --show-current          # must be master
git fetch origin && git merge --ff-only origin/master
git switch -c <type>/bh/<name>     # type: fix for a bug, feature otherwise
```

`<name>` is short, lowercase and hyphenated, in the style of existing branches
(`git branch -a --sort=-committerdate | head`). If the checkout is on another
branch or has uncommitted work, stop and ask: it may be another project in
flight. If the work builds on a branch that hasn't merged, ask whether to branch
from it instead.

Tell Ben the branch name in one line.

## 3. Build

- Run tooling through ddev: `ddev exec php artisan test --filter=...`,
  `ddev npm test`. (`ddev artisan` isn't available in the sandbox.)
- Feature tests that render a new Inertia page need `$this->withoutVite()`.
- Don't run `npm run build`: the browser gets the change through `ddev vite`.
- Don't commit: in this repo that waits for Ben to ask, and `/sh` does it.
- Follow the plan. If it turns out wrong, say so before going another way.

When it is built and its tests pass, say so and suggest `/sh`. Don't push.
