<!-- aps-agent-rules: start f55540fc5da9596de29fe4dbb6eaa3faaa0cceb9; generated, edit in APS-Conecta/.github -->
<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# AGENTS.md: APS-Conecta/IntraVox

These shared rules are written once in APS-Conecta/.github. The rules of this repo alone sit under "This repo", below the block.

- Language: code, identifiers, comments, tests, commits, PRs and issues are English. Text a person reads is Spanish (es-CL) in «tú». Domain terms keep the spelling `CONTEXT.md` gives them.
- Names: a shipped table, column, route, operation id or API field is never renamed; anything else is renamed only in code the change already touches.
- Change: the smallest change that fixes the root cause. DRY, KISS, YAGNI, SOLID.
- Gate: before a PR, run what CI runs (the "This repo" section lists the commands). A step not run is named in the PR, never reported as passed. Never weaken a gate; fix the input.
- Never hand-edit lockfiles, generated files, or dependency lists outside a ticket that names the dependency.
- One ticket per PR, holding every change its description claims; under 50 added lines of hand-written source (deleted lines don't count; generated output, upstream syncs and text-only rewrites excluded). A text-only rewrite changes only text a person reads (strings, prose and the tests that assert that text), never logic, names or structure.
- Commits and PR titles: English Conventional Commits; trailer `Assisted-by: <agent>:<model>`; author = the identity of `main`'s commits; no `Signed-off-by`; never force-push `main`.
- New files carry SPDX headers (`2026 APS Conecta`, `AGPL-3.0-or-later`).
- Secrets never appear on a command line or in a log.
- Security work starts with the repo's threat model when it has one.
- Cross-repo citations: `APS-Conecta/<repo>#N` and `<repo>#ADR-NNNN`.
- Agent skills: issues on GitHub (`APS-Conecta/IntraVox`) through `gh`, see `docs/agents/issue-tracker.md`; canonical triage labels, see `docs/agents/triage-labels.md`; `CONTEXT.md` plus `docs/adr/`, see `docs/agents/domain.md`.
- `docs/agents/` and `.github/workflows/aps-agent-rules.yml` are rendered with this block from APS-Conecta/.github: edit them there.
<!-- aps-agent-rules: end -->

## This repo

- **Fork of our own app:** upstream (`nextcloud/IntraVox`) is the engine; this repository is the suite's install of it.
  Pull upstream in. A pull that rewrites the local line is a rebase, and it follows the org
  runbook ([`docs/fork-rebase.md`](https://github.com/APS-Conecta/.github/blob/main/docs/fork-rebase.md)
  in APS-Conecta/.github). Keep local features few, and record every one in
  [docs/adr/0001](docs/adr/0001-fork-with-local-features.md) — a pull that touches a fork delta
  re-reads that ADR before it merges.
- **Generated artifacts:** `docs/route-table.md` and `docs/route-table.nl.md`
  (`npm run route-table`). `js/` is build output, untracked: the release workflow builds
  it (`.github/workflows/release.yml`); a clone runs `npm ci && npm run build`.
  `THIRD-PARTY-NOTICES.md` below its marker (`scripts/third-party-notices.js`; its header names the
  build it needs): a change of a shipped dependency regenerates it.
  aps-common's copies, `src/aps/` and `vendor/aps/common/src/`: `make aps-sync` writes them from a clone of
  APS-Conecta/aps-common beside this one, and `make aps-drift` fails when they are behind it.
- **Walls are load-bearing.** A refactor never removes the server-side guard (`PAGE_PROTECTED`).
- **The storage root is one configured name** (`groupfolder_name`,
  `lib/Service/Folder/MountName.php`), never a string literal — every resolver, the path stripper
  and the Files links go through it.
- **Gate before opening a PR:** every job that `.github/workflows/` runs on a pull request; its
  steps are the commands.
- **Browser seam (`tests/Browser`):** Playwright specs against a throwaway Nextcloud 34 with
  Team folders and this tree's IntraVox, driven by [`scripts/browser`](scripts/browser) and the
  job of [`.github/workflows/browser.yml`](.github/workflows/browser.yml), which splits the specs
  into parallel shards, each on its own instance; the shared fixtures
  (instance, sample accounts, the axe gate at WCAG 2.1 AA) live in `tests/Browser/support`, and
  each spec seeds its own sample data under `support/seeds/`. `npm run test:browser` (the
  `test:browser` script of [`package.json`](package.json)) runs the same check locally —
  instance up, the suite, instance down — once the app is built on Node >= 22.12
  (`@axe-core/playwright`'s floor, package-lock.json): `composer install --no-dev`,
  `npm ci && npm run build`, `npx playwright install chromium`.
