# ADR-0001 — fork with local features

- **Status:** accepted (2026-10-04)
- **Affects:** the documentation tree, the documentation links in `appinfo/info.xml`, and how this
  repository takes changes from upstream.

- **Status amended (2026-10-24, instalador #35):** the repository is a linear rebase onto
  upstream's main — upstream is the base, the local features are the commits on top — and
  it publishes itself: `.github/workflows/release.yml` calls the org's shared app-release
  workflow, `js/` is untracked build output the release builds, and the release tarball's
  runtime tree is governed by `.nextcloudignore`. A pull from upstream is a rebase, and a
  release is a `v<version>` tag — always `v` + the version `appinfo/info.xml` declares.

## Context

The suite's intranet is VoxCloud's IntraVox (`nextcloud/IntraVox`), an app this organisation ships
as its own (`APS-Conecta/IntraVox`). Two facts of the install differ from upstream's product: the
instance's content language is Spanish — the engine's enabled-languages default is `['es', 'en']`
with `es` primary, converged in
suite ADR-0014 —
and the storage root is a group folder named for staff, not for the app
(suite ADR-0016).
The site's structure arrives through the managed seed, and parts of it are walls. The news
widget's items carry a team label: an item shows the name of the folder directly under its
news source, the team that posted it (amended 2026-12-18, IntraVox#50).

Upstream's documentation corpus speaks for upstream's product: a Dutch manual set, sales
comparisons against SharePoint and Collectives, and upgrade notes for versions this fork never
ran. None of it describes what this fork ships, and maintaining a parallel manual the install
cannot use divides every future change by two.

## Decision

This repository is maintained as a fork with local features. Upstream remains the engine and is
pulled in; the fork's deltas are kept small and are recorded here — the language defaults, the
storage root, the managed seed and its walls, the documentation links that point at this fork,
the Spanish strings upstream has not translated yet (amended 2026-10-10, IntraVox#11), and
setup leaving the group folder's groups to the administrator once provisioned (amended
2026-11-12, gestion-aio#112), and the «Inicio» local features of spec IntraVox#34 (amended
2026-12-22, IntraVox#35): the app block, the news team label, the aviso notification, the site
header, the site command and the browser test seam; and aps-common's committed subtree with the
shared loading screen it draws (amended 2026-12-26, APS-Conecta/.github#117). Upstream offers none
of them.
The documentation is this fork's own, written once, in English: upstream's Dutch corpus and sales
comparisons are retired (2026-10-04), and facts that live outside this repository are cited to
their owner, never restated.

## Consequences

- A pull from upstream that rewrites the news services or the news item component keeps the
  team label: the news endpoint adds the item field `team` (the folder directly under the
  news source, or null) and the item renders it as a small label with the title
  (IntraVox#50).
- A pull from upstream re-checks this ADR's delta list against what arrived; a conflict is decided
  here, not silently in the merge.
- Upstream documentation that arrives in a pull is reconciled against this decision before it
  ships — the Dutch manual corpus and the sales comparisons stay retired.
- The generated `docs/route-table.nl.md` stays: `npm run route-table` regenerates it from this
  fork's routes, like the English table.
- This fork's agent rules (`AGENTS.md`) and vocabulary (`CONTEXT.md`) bind every change.
- Spanish strings that upstream's Transifex has not translated are added by hand to
  `l10n/es.{js,json}` and `l10n/es_CL.{js,json}` (IntraVox#11: «Pages», «On this page»,
  «Enter text …» and the two save-conflict messages), worded register-neutral because upstream's
  Spanish uses «tú». This fork has no Transifex bot, so nothing here deletes them. A pull that
  rewrites those files carries them over, and an upstream translation of the same msgid replaces
  ours, except in the texts for staff: their Spanish calls the app «Inicio», and
  `SpanishAppNameTest` names each one that says «IntraVox» (IntraVox#188).
- `FolderContext::intraVox()` throws `StorageRootNotFoundException` when the account has no storage
  root, and `ApiController::listPages()` answers an empty list by that class. A pull keeps both over
  upstream's search for the English words in the message, which misses in a translated language
  (IntraVox#199).
- Once provisioned, setup leaves a group folder that was already there to the administrator:
  `SetupService::configureGroupfolderPermissions()` returns before it adds any group, and only a
  folder the same run created gets IntraVox's groups and their rights (gestion-aio#112).
  Upstream's #113 stops resetting the rights but still re-adds every group, and a re-added group
  gets Groupfolders' default, every permission. A pull that rewrites that method keeps the early
  return.
- The release is `.github/workflows/release.yml`, never upstream's untracked `create-release.sh`. A pull
  keeps these lines of ours over upstream's:
  - `package.json` has no `release`, `deploy` or `deploy:demo` script, and `scripts/sync-version.js`,
    `phpstan.neon`, `docs/architecture/overview.md` and `docs/architecture/transifex-integration.md`
    name only commands that are in this repository (IntraVox#178).
  - `.nextcloudignore`, `scripts/check-package-contents.sh` and its self-test in `ci.yml` leave out
    `changelog.d/`, the app's own `tests/` (IntraVox#209) and the tests and examples of `lsolesen/pel`,
    and the script reads the archive's listing without a pipe (IntraVox#183). The «Package contents» job of `release.yml` runs the script
    on the archive that the release packs (IntraVox#197).
  - `docs/architecture/testing.md` says that no workflow runs the integration suite, and that its
    script needs a `deploy.sh` of one's own (IntraVox#185).
- The usage report to VoxCloud is off until an administrator turns it on: `TelemetryService::isEnabled()`
  reads `telemetry_enabled` with the default `'false'`, where upstream's is `'true'`. A pull keeps ours
  (IntraVox#215).
- A pull leaves out two parts of upstream that do nothing here:
  - `FeedRefreshJob` and its entry in `appinfo/info.xml`: it filled cache entries under keys that no
    widget reads (IntraVox#190).
  - `lib/Activity/` and its registration in `Application::register()`: Nextcloud 34's registration
    context has no method for an activity provider or setting, and the app publishes no activity
    event (IntraVox#201).
- Every wait is aps-common's (APS-Conecta/.github#117): `StartupScreen` inside the mount point of
  `templates/main.php` and `templates/settings/admin.php`, and `Spinner` in `src/`, at its own size
  in a wait and with `in-button` as the icon of a busy button, which keeps its label. A pull converts
  the loading texts, the rings and the «Saving …» button labels it brings, and keeps these:
  - `src/aps/` and `vendor/aps/common/src/` are copies that `make aps-sync` writes and `make aps-drift`,
    in `ci.yml`, compares; `composer.json` autoloads `APS\Common\` from the second, and `.gitignore`
    lets it in.
  - The step beside an import's or export's progress bar stays as text, marked
    `loading-check: status line`.
- The «Inicio» local features are kept on every pull from upstream; a pull that rewrites their
  files re-applies them (spec IntraVox#34):
  - **App block:** a widget type that renders another app's Nextcloud dashboard widget for the
    viewer; the page sanitizer's widget whitelist carries it. The page editor's widget picker
    offers it, with its own settings editor, and the picker's cards are buttons so a keyboard
    reaches them (IntraVox#49). When a page is viewed, a heading row with only app blocks
    below it, up to the next heading row, hides until one of them shows; a pull that rewrites
    `PageViewer.vue` keeps this (IntraVox#135).
  - **News team label:** the item field `team` above, plus the «Aviso» template and the Avisos
    pages setting upstream's page-level reactions on and comments off, on avisos only.
  - **Aviso notification:** a page under «Avisos/Establecimiento» notifies the storage root's
    readers once, when it is first published; other avisos notify nobody.
  - **Site header:** one site-wide header, pinned while scrolling, built from Nextcloud's theming
    variables.
  - **Site command:** the occ command that writes the managed seed, the navigation and the site
    header from the establishment's facts. A newer «Inicio» that a run could not write is kept, and the
    admin settings adopt it (IntraVox#43). A run ends by indexing the language's pages whose index
    row is missing or stale, and the index walk, the reindex command's included, dates a row by the
    page's own modification time; a pull that rewrites PageMaintenanceService or PageIndexService
    keeps both (IntraVox#108).
  - **Health days' order:** the site command keeps the Efemérides link in the app config
    (`SiteService::EFEMERIDES_KEY`), and `CalendarService::getEvents()` answers a calendar block that
    reads that link alone with the days of today and later first, then what began before today, by the
    person's day (IntraVox#227).
  - **Meetings without health days:** `AppBlockService::getBlock()` leaves the events of that same
    link out of the app block that shows Calendario's widget, told by the UID in each item's link,
    before it cuts to the block's count (IntraVox#228).
  - **Adding the health days to Calendario:** `PageController::provideAppInitialState()` gives an
    account that same link outside a public share, and `HealthDaysSubscribe`, in the calendar block
    that reads that link alone, has a button whose request makes `HealthDaysService` share that
    calendar with the session's account, read only. OCP has no way to share a calendar, so that
    service, and it alone, calls Nextcloud's private `CalDavBackend` and `Calendar`: re-read them on
    a new major version of Nextcloud. A pull that rewrites `CalendarWidget.vue` keeps the button
    (IntraVox#229).
  - **One-row links:** the Links widget's «row» layout, a navigation landmark with a list per
    link group that scrolls sideways; a link opens in its stored target, and a url under `/apps/`
    is resolved below Nextcloud's own address. «Inicio»'s accesos use it (IntraVox#53).
  - **Breadcrumb:** the first entry, on a public share of a whole language too, is the homepage
    `HomepageResolverService` names, never the menu's first item, and `HomeCrumbLabel` labels it.
    The resolver also reads a normalised `home/home.json`, and answers for a public share from the
    shared folder; a pull that rewrites BreadcrumbBuilder, BreadcrumbService, ShareBreadcrumbBuilder
    or HomepageResolverService keeps this (IntraVox#114).
  - **Named facet values:** a People widget facet may name the only values it offers, a group
    facet is labelled with group display names, and a «not in» group filter keeps that facet (the
    Directorio, IntraVox#41).
  - **The person's language:** `FolderContext::userLanguage()` answers the language Nextcloud
    gives the account (the forced one, else its own, else the browser's, else the server's
    default), and the site command writes in `es` (`InicioPage::LANGUAGE`) whatever language
    `admin` has (IntraVox#152). The RSS feed (its owner's language), the feed reader and the title
    search ask it too (IntraVox#154). The feed reader keeps an RSS source's cache entry per
    language (IntraVox#169).
  - **Addresses outside ASCII:** `UrlSanitizer` percent-encodes the spaces and the characters
    outside ASCII that upstream cuts from the address of a link (a phone number still drops them),
    and the App block passes its buttons', its items' and the widget's own address through it
    (IntraVox#180).
  - **Browser test seam:** a CI job that runs a real Nextcloud with the site command and drives
    it with a browser, axe included.
