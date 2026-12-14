<!-- aps-agent-rules: start 683480799c1ec8bc422e3ac1b5788e418bba62ff; generated, edit in APS-Conecta/.github -->
<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# AGENTS.md: APS-Conecta/IntraVox

These shared rules are written once in APS-Conecta/.github. The rules of this repo alone sit under "This repo", below the block.

- Language: code, identifiers, comments, tests, commits, PRs and issues are English. Text a person reads is Spanish (es-CL) in «tú». Domain terms keep the spelling `CONTEXT.md` gives them.
- Names: a shipped table, column, route, operation id or API field is never renamed; anything else is renamed only in code the change already touches.
- Change: the smallest change that fixes the root cause. DRY, KISS, YAGNI, SOLID.
- Gate: before a PR, run what CI runs (the "This repo" section lists the commands). A step not run is named in the PR, never reported as passed. Never weaken a gate; fix the input.
- Never hand-edit lockfiles, generated files, or dependency lists outside a ticket that names the dependency.
- One ticket per PR, holding every change its description claims; under 50 lines of hand-written source (generated output and upstream syncs excluded).
- Commits and PR titles: English Conventional Commits; trailer `Assisted-by: <agent>:<model>`; author = the identity of `main`'s commits; no `Signed-off-by`; never force-push `main`.
- New files carry SPDX headers (`2026 APS Conecta`, `AGPL-3.0-or-later`).
- Secrets never appear on a command line or in a log.
- Security work starts with the repo's threat model when it has one.
- Cross-repo citations: `APS-Conecta/<repo>#N` and `<repo>#ADR-NNNN`.
- Agent skills: issues on GitHub (`APS-Conecta/IntraVox`) through `gh`, see `docs/agents/issue-tracker.md`; canonical triage labels, see `docs/agents/triage-labels.md`; `CONTEXT.md` plus `docs/adr/`, see `docs/agents/domain.md`.
- `docs/agents/` and `.github/workflows/aps-agent-rules.yml` are rendered with this block from APS-Conecta/.github: edit them there.
<!-- aps-agent-rules: end -->

## This repo

# AGENTS.md — IntraVox

The suite's intranet: a fork of VoxCloud's IntraVox (`nextcloud/IntraVox`) that APS Conecta ships
as its own app. Pages are folders and files in a group folder; communications teams publish, staff
read. What this fork changed and why is
[docs/adr/0001](docs/adr/0001-fork-with-local-features.md).

## How we work

- **Fork of our own app:** upstream is the engine; this repository is the suite's install of it.
  Pull upstream in. A pull that rewrites the local line is a rebase, and it follows the org
  runbook ([`docs/fork-rebase.md`](https://github.com/APS-Conecta/.github/blob/main/docs/fork-rebase.md)
  in APS-Conecta/.github). Keep local features few, and record every one in
  [docs/adr/0001](docs/adr/0001-fork-with-local-features.md) — a pull that touches a fork delta
  (language defaults, the storage root, walls, the managed seed, setup's group grants) re-reads that ADR before it merges.
- **Language reality:** the engine's content languages are `['es', 'en']` with `es` primary
  (suite ADR-0014).
  This repository's code, docs and commits are English.
- **Coordination:** Conventional Commits; `main` is the trunk. This GitHub repository is a mirror
  that receives `main` and release tags — day-to-day branches are developed and gated upstream of
  the mirror (`.github/workflows/ci.yml` records this).
- **Never edit generated artifacts:** `docs/route-table.md` and `docs/route-table.nl.md`
  (`npm run route-table`). `js/` is build output, untracked: the release workflow builds
  it (`.github/workflows/release.yml`); a clone runs `npm ci && npm run build`.

## Invariants

- **Walls are load-bearing.** A page whose JSON carries `"protected": true` refuses delete and
  move on the server (`PAGE_PROTECTED`), a client can never raise the flag, and the wall set comes
  from the managed seed or from `occ intravox:protect`
  (`lib/Command/ProtectPageCommand.php`, `lib/Service/Write/PageProtectionService.php`).
  A refactor never removes the server-side guard.
- **The storage folder is one configured name** (`groupfolder_name`,
  `lib/Service/Folder/MountName.php`), never a string literal — every resolver, the path stripper
  and the Files links go through it.
- **Gate before opening a PR** — what `ci.yml` runs: `php -l` over `lib/` and `tests/`,
  `composer test:unit`, `composer lint:phpstan` (its baseline only shrinks), and the
  packaging guard's self-test; plus `npm run route-table` leaving a clean tree. A step you
  could not run is named in the PR, never reported as passed.
