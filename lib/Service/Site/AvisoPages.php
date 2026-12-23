<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\Cache\PageCacheInvalidator;
use OCA\IntraVox\Service\NavigationService;
use OCA\IntraVox\Service\Write\PageFiles;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * The avisos on a run of the site command (spec IntraVox#34, «The site command»): the
 * Avisos page with its menu entry, «Avisos/Establecimiento», one «Avisos/<equipo>» folder
 * per team and the «Aviso» template. Each is written only when missing and never removed; a
 * renamed team's folder moves with it. The pages are written as files, so no
 * PageCreatedEvent reaches the aviso notification.
 */
final class AvisoPages {

    /** Reactions on, comments off: upstream's page-level settings. */
    private const SETTINGS = ['allowReactions' => true, 'allowComments' => false, 'allowCommentReactions' => false];

    private const ESTABLISHMENT_PAGE = 'page-avisos-establecimiento';

    private const TEAM_PAGE_PREFIX = 'page-avisos-equipo-';

    /** Whether this run wrote or moved anything, so the page caches are stale. */
    private bool $changed = false;

    public function __construct(
        private NavigationService $navigation,
        private PageCacheInvalidator $cacheInvalidator,
    ) {
    }

    /** A team's avisos folder under the language folder: a folder name holds no slash. */
    public static function path(string $team): string {
        return 'Avisos/' . self::folderName($team);
    }

    /** Whether a page is one of the command's folder pages, which the news walks do not list. */
    public static function isFolderPage(string $uniqueId): bool {
        return $uniqueId === self::ESTABLISHMENT_PAGE || str_starts_with($uniqueId, self::TEAM_PAGE_PREFIX);
    }

    private static function folderName(string $team): string {
        return str_replace(['/', '\\'], '-', $team);
    }

    private static function pageId(array $team): string {
        return self::TEAM_PAGE_PREFIX . TeamPage::safeId($team['id']);
    }

    /**
     * @param Folder $root the language folder
     * @param array $teams the teams that get a Team page
     * @param array $written the name the command last wrote for each team id
     */
    public function apply(Folder $root, array $teams, array $written): void {
        $fresh = !$root->nodeExists('Avisos/Avisos.json');
        $avisos = $this->write($root, 'Avisos', $this->page('page-avisos', 'Avisos', 'Avisos'));
        if ($avisos !== null) {
            // Right after the page: a run that stops later does not find it missing again.
            if ($fresh) {
                $this->addMenuEntry();
            }
            $this->write($avisos, 'Establecimiento', $this->page(self::ESTABLISHMENT_PAGE, 'Establecimiento', 'Avisos/Establecimiento'));
            $this->follow($avisos, $teams, $written);
            foreach ($teams as $team) {
                $this->write($avisos, self::folderName($team['name']), $this->page(self::pageId($team), $team['name'], self::path($team['name'])));
            }
        }
        $templates = $this->folder($root, '_templates');
        if ($templates !== null) {
            $this->write($templates, 'aviso', $this->template());
        }
        if ($this->changed) {
            $this->cacheInvalidator->invalidate();
            $this->changed = false;
        }
    }

    /**
     * Moves the folder of each renamed team to its new name, by way of a hidden one so
     * that two teams can swap names. A folder already under the new name takes the
     * avisos in, each under a free name; the old folder then stays with its own page.
     * A run that stops half way is taken up by the next: the record still has the old name.
     */
    private function follow(Folder $avisos, array $teams, array $written): void {
        $renamed = [];
        foreach ($teams as $team) {
            $was = $written[$team['id']]['name'] ?? null;
            if ($was === null || self::folderName($was) === self::folderName($team['name'])) {
                continue;
            }
            $old = self::folderName($was);
            $staging = '_moving-' . TeamPage::safeId($team['id']);
            $folder = $avisos->nodeExists($old) ? $avisos->get($old) : null;
            // A staging left by a stopped run is taken up as it is, and after such a run
            // the old name may already hold another team's folder.
            $others = array_diff(array_map(self::pageId(...), $teams), [self::pageId($team)]);
            if ($folder instanceof Folder && !$avisos->nodeExists($staging) && !in_array($this->uniqueId($folder, $old), $others, true)) {
                $this->move($folder, $avisos->getPath() . '/' . $staging);
            }
            $renamed[$staging] = [$old, self::folderName($team['name']), $was, $team['name']];
        }
        foreach ($renamed as $staging => [$old, $new, $was, $name]) {
            $folder = $avisos->nodeExists($staging) ? $avisos->get($staging) : null;
            if (!$folder instanceof Folder) {
                continue;
            }
            if ($avisos->nodeExists($new)) {
                $target = $avisos->get($new);
                if ($target instanceof Folder) {
                    $this->merge($folder, $target, $old);
                }
                // Another renamed team may hold the old name: the leftover page then stays
                // hidden, under a name no later staging takes.
                $home = $avisos->nodeExists($old) ? $this->freeName($avisos, '_left-' . $old) : $old;
                $this->move($folder, $avisos->getPath() . '/' . $home);
                continue;
            }
            if ($folder->nodeExists($old . '.json')) {
                $this->move($folder->get($old . '.json'), $folder->getPath() . '/' . $new . '.json');
            }
            // Also a page a stopped run renamed and did not rewrite.
            if ($folder->nodeExists($new . '.json')) {
                $this->retitle($folder->get($new . '.json'), [$was, $name], [self::path($was), self::path($name)]);
            }
            $this->move($folder, $avisos->getPath() . '/' . $new);
        }
    }

    /** The uniqueId of the folder's own page, or null. */
    private function uniqueId(Folder $folder, string $name): mixed {
        $file = $folder->nodeExists($name . '.json') ? $folder->get($name . '.json') : null;
        return $file instanceof File ? json_decode($file->getContent())->uniqueId ?? null : null;
    }

    /** $name, or $name with the first number that makes it free in $folder. */
    private function freeName(Folder $folder, string $name): string {
        $free = $name;
        for ($i = 2; $folder->nodeExists($free); $i++) {
            $free = $name . '-' . $i;
        }
        return $free;
    }

    /** Moves everything but the folder's own page and media into $target, overwriting nothing. */
    private function merge(Folder $folder, Folder $target, string $own): void {
        foreach ($folder->getDirectoryListing() as $node) {
            $name = $node->getName();
            if (in_array($name, [$own . '.json', 'images', '_media'], true)) {
                continue;
            }
            $free = $this->freeName($target, $name);
            // A page folder's JSON carries the folder's name.
            if ($free !== $name && $node instanceof Folder && $node->nodeExists($name . '.json')) {
                $this->move($node->get($name . '.json'), $node->getPath() . '/' . $free . '.json');
            }
            $this->move($node, $target->getPath() . '/' . $free);
        }
    }

    private function move(mixed $node, string $path): void {
        PageFiles::retry(fn () => $node->move($path));
        $this->changed = true;
    }

    /**
     * Rewrites the title and the news source that still hold the team's old name.
     *
     * @param array{string,string} $title [old, new]
     * @param array{string,string} $source [old, new]
     */
    private function retitle(mixed $file, array $title, array $source): void {
        if ($file instanceof File && TeamPage::rewrite($file, $title, ['sourcePath' => $source]) !== null) {
            $this->changed = true;
        }
    }

    /** The folder $name under $parent, made when missing; null when a file holds the name. */
    private function folder(Folder $parent, string $name): ?Folder {
        $folder = $parent->nodeExists($name) ? $parent->get($name) : $parent->newFolder($name);
        return $folder instanceof Folder ? $folder : null;
    }

    /** The page folder $name under $parent, its page written when missing. */
    private function write(Folder $parent, string $name, array $page): ?Folder {
        $folder = $this->folder($parent, $name);
        if ($folder !== null && !$folder->nodeExists($name . '.json')) {
            PageFiles::create($folder, $name . '.json', $page);
            $this->changed = true;
        }
        return $folder;
    }

    /** A page that lists the avisos under $source, newest first (the news widget's limit is 20). */
    private function page(string $id, string $title, string $source): array {
        return [
            'uniqueId' => $id,
            'title' => $title,
            'settings' => self::SETTINGS,
            'layout' => ['rows' => [[
                'columns' => 1,
                'widgets' => [
                    ['type' => 'news', 'column' => 1, 'order' => 1, 'title' => '', 'sourcePath' => $source, 'limit' => 20, 'sortBy' => 'modified', 'sortOrder' => 'desc'],
                ],
            ]]],
        ];
    }

    /** The «Aviso» template: the page's title is the aviso's, then its date, text and image. */
    private function template(): array {
        return [
            'uniqueId' => 'template-aviso',
            'title' => 'Aviso',
            'description' => 'Un aviso con título, fecha, texto e imagen.',
            'isTemplate' => true,
            'settings' => self::SETTINGS,
            'layout' => ['rows' => [[
                'columns' => 1,
                'widgets' => [
                    ['type' => 'text', 'column' => 1, 'order' => 1, 'content' => 'Fecha: (escribe la fecha)'],
                    ['type' => 'text', 'column' => 1, 'order' => 2, 'content' => 'Escribe aquí tu aviso.'],
                    ['type' => 'image', 'column' => 1, 'order' => 3, 'src' => '', 'alt' => ''],
                ],
            ]]],
        ];
    }

    /** Puts «Avisos» before «Equipos», once: from then on the entry is the editors'. */
    private function addMenuEntry(): void {
        $navigation = $this->navigation->getNavigation();
        $items = $navigation['items'] ?? [];
        $ids = array_column($items, 'id');
        if (in_array('site-avisos', $ids, true)) {
            return;
        }
        $at = array_search('site-equipos', $ids, true);
        array_splice($items, $at === false ? count($items) : $at, 0, [
            ['id' => 'site-avisos', 'title' => 'Avisos', 'uniqueId' => 'page-avisos', 'url' => null, 'target' => null, 'children' => []],
        ]);
        $this->navigation->saveNavigation(['items' => $items] + $navigation);
    }
}
