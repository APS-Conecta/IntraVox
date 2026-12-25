# IntraVox

The context of the suite's intranet: one app that turns Nextcloud Files into a publishing
platform — pages as folders, widgets as the building blocks, a wall that cannot move, one
content language per install. The terms are English because the code is; each entry cites the
code that makes it true.

## The app

**Fork** — this repository is APS Conecta's fork of VoxCloud's IntraVox; `appinfo/info.xml` names
upstream in `<repository>` and `<bugs>` and this fork in `<documentation>`. The fork's own deltas
are recorded in [docs/adr/0001](docs/adr/0001-fork-with-local-features.md).
_Avoid_: "the upstream app" for what ships here — what ships is the fork.

**Page** — a folder `<pageId>/` holding `<pageId>.json` (widgets, layout) and `_media/`, created
by `lib/Service/Write/PageWriteService.php` (`createPageAtPath()`). Everything Nextcloud gives a
folder — sharing, ACL, versions, trash — the page inherits; IntraVox reimplements none of it.

**Widget** — the block a page is built from. The set: text, heading, image, links, divider, video,
news, people, calendar, feed, photo story, file story, app block (`ALLOWED_WIDGET_TYPES` in
`lib/Service/Sanitize/PageShapeSanitizer.php`; rendered by `src/components/Widget.vue`).

**App block** — a widget of type `app` that shows an installed app's dashboard widget items
to the viewer: its config is the dashboard widget's id, a title and an item count
(`lib/Service/Sanitize/PageShapeSanitizer.php`, `case 'app'`). The server reads the items
for the session's user through core's `OCP\Dashboard\IManager` — the V2 item API when the
widget has it, the V1 one otherwise
(`lib/Service/AppBlock/AppBlockService.php`) — so it works with the Dashboard app off;
nothing renders for a widget id registered nowhere or unavailable to the viewer, on a public
share (`src/components/Widget.vue`), or past the request's time limit
(`src/components/AppBlockWidget.vue`). _Avoid_: "dashboard block" — the block is the page
widget, and it never needs the Dashboard app.

**Wall (protected page)** — a page whose JSON carries `"protected": true`: editable, never
deletable or movable — the server refuses both (`PAGE_PROTECTED`,
`lib/Service/Write/PageProtectionService.php`), a client can never raise the flag, and
`occ intravox:protect` (`lib/Command/ProtectPageCommand.php`) is the deliberate two-step that
lowers one. Walls come from the managed seed for the sections a site declares as wall.
_Avoid_: "locked" — a lock is the short-lived edit guard (`lib/Service/PageLockService.php`).

**Storage root** — the group folder every page lives under, read from one app value,
`groupfolder_name`, default «IntraVox» (`lib/Service/Folder/MountName.php:22`). An install names
it what its staff recognise — «Intranet» — per
suite ADR-0016.

**Managed seed** — the site's declared page tree, imported by `occ intravox:import` through
`lib/Service/Import/ManagedTreeImporter.php`; with `--skip-existing` it never overwrites a page,
file or image that a staff edit touched.

**App block** («Bloque de aplicación») — a widget that shows the viewer's own items from another
app's Nextcloud dashboard widget (title, subtitle, link, icon, the widget's own buttons and an
«Abrir …» link). It returns nothing, and the block hides, when that widget is not registered, not
available to the viewer, or the page is viewed through a public share. Local to this fork (ADR-0001).

**Site header** — the one site-wide header every page shows, pinned while scrolling: the
establishment's name, its «comuna · servicio de salud» line and the navigation. Configured once
like the footer; its colours come from Nextcloud's theming variables only. Local to this fork.

**Site command** — the one occ command gestion-aio calls on install and every upgrade. It takes
the establishment's facts (name, comuna, servicio de salud, teams by kind, installed apps, the
Efemérides link) and
imports the managed seed with skip-existing semantics, then writes the navigation and the site
header, all in Spanish whatever language the account that runs it has. «Inicio» is replaced only while nobody edited it; otherwise the administrators are told a
new one is waiting, and one action in the admin settings adopts it. Local to this fork.

**Aviso** — a page under «Avisos/Establecimiento» (the establishment's) or «Avisos/<equipo>» (a
team's), shown by the news widget with the team that posted it. Avisos take reactions and no
comments. An establishment aviso notifies the storage root's readers once, at the first save
that leaves it published (`lib/Listener/AvisoNotificationListener.php`); a team aviso notifies
nobody. The site command writes these folders, the «Avisos» page that lists them and the «Aviso»
template. Local to this fork.

**Team page** — the page the site command writes for a team declared in «Equipos» (sector,
programa or unidad): the recent files of its shared folder (the facts' `folder`, else the team's
name), its avisos and its jefatura. A new team adds the page and
a navigation entry, a renamed team (same id) renames both, a removed team's entry is dropped and
its page is kept. An entry an editor moved stays where it is. The private unidades get none. Local
to this fork.

**Fixed pages** — «Protocolos y normativa» (the files of the shared folder of that name),
«Directorio» (every account but the service ones, with a «Categoría» filter on the category
groups the facts name) and «Ayuda». The site command writes each once, with its menu entry
(`lib/Service/Site/FixedPages.php`). Local to this fork.

## Content and metadata

**Language reality** — the engine's enabled-languages default is `['es', 'en']` with `es`
primary (`lib/Service/LanguageService.php:44`); the instance's content language is Spanish, per
suite ADR-0014,
and the admin UI no longer writes the key. Documentation is English, written once for this fork.

**MetaVox** — upstream's companion app that adds structured metadata to group folders; detected
at runtime (`lib/Service/MetaVoxImportService.php`), and every feature that uses it — import,
photo-story filtering — degrades gracefully when it is absent.
