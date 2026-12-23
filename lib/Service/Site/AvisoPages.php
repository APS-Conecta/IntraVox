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

    /** Whether this run wrote or moved anything, so the page caches are stale. */
    private bool $changed = false;

    public function __construct(
        private NavigationService $navigation,
        private PageCacheInvalidator $cacheInvalidator,
    ) {
    }

    /** The name of a team's folder under «Avisos»: a folder name holds no slash. */
    public static function folderName(string $team): string {
        return str_replace(['/', '\\'], '-', $team);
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
            $this->write($avisos, 'Establecimiento', $this->page('page-avisos-establecimiento', 'Establecimiento', 'Avisos/Establecimiento'));
            $this->follow($avisos, $teams, $written);
            foreach ($teams as $team) {
                $folder = self::folderName($team['name']);
                $id = 'page-avisos-equipo-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $team['id']);
                $this->write($avisos, $folder, $this->page($id, $team['name'], 'Avisos/' . $folder));
            }
        }
        $templates = $this->folder($root, '_templates');
        if ($templates !== null) {
            $this->write($templates, 'aviso', $this->template());
        }
        if ($fresh) {
            $this->addMenuEntry();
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
            $staging = '_moving-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $team['id']);
            $folder = $avisos->nodeExists($old) ? $avisos->get($old) : null;
            if ($folder instanceof Folder) {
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
                // Another renamed team may hold the old name: the leftover page then stays hidden.
                if (!$avisos->nodeExists($old)) {
                    $this->move($folder, $avisos->getPath() . '/' . $old);
                }
                continue;
            }
            if ($folder->nodeExists($old . '.json')) {
                $file = $folder->get($old . '.json');
                $this->move($file, $folder->getPath() . '/' . $new . '.json');
                $this->retitle($folder->get($new . '.json'), [$was, $name], ['Avisos/' . $old, 'Avisos/' . $new]);
            }
            $this->move($folder, $avisos->getPath() . '/' . $new);
        }
    }

    /** Moves everything but the folder's own page and media into $target, overwriting nothing. */
    private function merge(Folder $folder, Folder $target, string $own): void {
        foreach ($folder->getDirectoryListing() as $node) {
            $name = $node->getName();
            if (in_array($name, [$own . '.json', 'images', '_media'], true)) {
                continue;
            }
            $free = $name;
            for ($i = 2; $target->nodeExists($free); $i++) {
                $free = $name . '-' . $i;
            }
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
        if (!$file instanceof File) {
            return;
        }
        PageFiles::retry(function () use ($file, $title, $source): void {
            // Objects, not arrays: an editor's empty object must not come back as a list.
            $page = json_decode($file->getContent());
            if (!$page instanceof \stdClass) {
                return;
            }
            $before = json_encode($page);
            if (($page->title ?? null) === $title[0]) {
                $page->title = $title[1];
            }
            TeamPage::move($page, ['sourcePath' => $source]);
            if (json_encode($page) !== $before) {
                $file->putContent(json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            }
        });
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
