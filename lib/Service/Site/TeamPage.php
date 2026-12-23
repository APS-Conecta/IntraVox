<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\Cache\PageCacheInvalidator;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Service\Write\PageFiles;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * A Team page's file on a run of the site command: written into its own page
 * folder when missing, never removed, and rewritten only when its team's name
 * or jefatura changes, where a value still equals what the command wrote.
 */
final class TeamPage {

    public function __construct(
        private PageCacheInvalidator $cacheInvalidator,
        private PageIndexService $pageIndex,
    ) {
    }

    /** A team's stable id as a file name and a uniqueId hold it. */
    public static function safeId(string $id): string {
        return preg_replace('/[^A-Za-z0-9_-]/', '-', $id);
    }

    /** The Team page's uniqueId, from the team's stable id. */
    public static function id(array $team): string {
        return 'page-equipo-' . self::safeId($team['id']);
    }

    /**
     * Writes the Team page into its own folder, or has the page already there follow its team.
     *
     * @param ?array $was the name and jefatura the command last wrote for this team
     */
    public function write(Folder $root, array $team, ?array $was): void {
        $id = self::id($team);
        $folder = $root->nodeExists($id) ? $root->get($id) : $root->newFolder($id);
        if (!$folder instanceof Folder) {
            return;
        }
        if (!$folder->nodeExists($id . '.json')) {
            $folder->newFile($id . '.json', json_encode($this->page($id, $team), JSON_UNESCAPED_UNICODE));
            return;
        }
        $file = $folder->get($id . '.json');
        if ($file instanceof File && $was !== null && ($was['name'] !== $team['name'] || $was['jefatura'] !== $team['jefatura'])) {
            $this->follow($root->getName(), $folder, $file, $was, $team);
        }
    }

    /**
     * Rewrites the title and the block values that still hold what the command wrote for the team,
     * in the file and in the page's index row when it has one.
     */
    private function follow(string $language, Folder $folder, File $file, array $was, array $team): void {
        $moves = [
            'folderPath' => [$was['name'], $team['name']],
            'sourcePath' => [AvisoPages::path($was['name']), AvisoPages::path($team['name'])],
            'value' => [$was['jefatura'], $team['jefatura']],
        ];
        $page = self::rewrite($file, [$was['name'], $team['name']], $moves);
        if ($page === null) {
            return;
        }
        self::reindex($this->pageIndex, $this->cacheInvalidator, (array)$page, $language, $folder, $file);
    }

    /** After a rewrite of a page file: the page's index row, when it has one, and the caches. */
    public static function reindex(PageIndexService $pageIndex, PageCacheInvalidator $cacheInvalidator, array $page, string $language, Folder $folder, File $file): void {
        // indexPage() would also add a row, so only a page that has one is indexed.
        if ($pageIndex->getPage($page['uniqueId'], $language) !== null) {
            $pageIndex->indexPage($page, $language, $folder->getPath(), $file->getId(), $folder->getId());
        }
        $cacheInvalidator->invalidate();
    }

    /**
     * Rewrites the title and the block values of a page file that still hold the old ones.
     * Returns the page it wrote, or null when it wrote nothing.
     *
     * @param array{string,string} $title [old, new]
     * @param array<string,array{string,string}> $moves [old, new] by key
     */
    public static function rewrite(File $file, array $title, array $moves): ?\stdClass {
        $written = null;
        // Read on each try: an editor can save while a lock makes the write wait.
        PageFiles::retry(function () use ($file, $title, $moves, &$written): void {
            // Objects, not arrays: an editor's empty object must not come back as a list.
            $page = json_decode($file->getContent());
            if (!$page instanceof \stdClass) {
                return;
            }
            $before = json_encode($page);
            if (($page->title ?? null) === $title[0]) {
                $page->title = $title[1];
            }
            self::move($page, $moves);
            if (json_encode($page) !== $before) {
                $file->putContent(json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $written = $page;
            }
        });
        return $written;
    }

    /**
     * Replaces, at any depth, each key of $moves that holds its old value; «value» only in a filter on «role».
     *
     * @param array<string,array{string,string}> $moves [old, new] by key
     * @param-out object|array<mixed> $node
     */
    private static function move(object|array &$node, array $moves): void {
        foreach ($node as $key => &$value) {
            if (is_object($value) || is_array($value)) {
                self::move($value, $moves);
            } elseif (isset($moves[$key]) && $value === $moves[$key][0] && ($key !== 'value' || ($node->fieldName ?? null) === 'role')) {
                $value = $moves[$key][1];
            }
        }
    }

    /** Archivos recientes, avisos del equipo and the jefatura of the team. */
    private function page(string $id, array $team): array {
        return [
            'uniqueId' => $id,
            'title' => $team['name'],
            'layout' => ['rows' => [[
                'columns' => 1,
                'widgets' => [
                    ['type' => 'file-story', 'column' => 1, 'order' => 1, 'config' => ['folderPath' => $team['name'], 'mode' => 'list']],
                    ['type' => 'news', 'column' => 1, 'order' => 2, 'title' => 'Avisos del equipo', 'sourcePath' => AvisoPages::path($team['name'])],
                    ['type' => 'people', 'column' => 1, 'order' => 3, 'title' => 'Jefatura', 'selectionMode' => 'filter', 'filters' => [
                        ['fieldName' => 'role', 'operator' => 'equals', 'value' => $team['jefatura']],
                    ]],
                ],
            ]]],
        ];
    }
}
