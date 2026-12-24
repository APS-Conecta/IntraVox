<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\NavigationService;
use OCA\IntraVox\Service\Write\PageFiles;
use OCP\Files\Folder;

/**
 * What the site command's page writers share: a page folder, its page written when missing
 * and never again, and the menu entry that goes with it. The pages are written as files, so
 * no PageCreatedEvent reaches the aviso notification.
 */
final class SitePages {

    public function __construct(
        private NavigationService $navigation,
    ) {
    }

    /** The folder $name under $parent, made when missing; null when a file holds the name. */
    public function folder(Folder $parent, string $name): ?Folder {
        $folder = $parent->nodeExists($name) ? $parent->get($name) : $parent->newFolder($name);
        return $folder instanceof Folder ? $folder : null;
    }

    /** Writes $page as the page of $folder, named $name, when it is missing; true when it wrote. */
    public function write(Folder $folder, string $name, array $page): bool {
        if ($folder->nodeExists($name . '.json')) {
            return false;
        }
        PageFiles::create($folder, $name . '.json', $page);
        return true;
    }

    /**
     * Adds a page's menu entry before the entry $before, or at the end. Called only right after
     * the page is first written: from then on the entry is the editors', and stays removed.
     */
    public function addMenuEntry(string $id, string $title, string $pageId, ?string $before = null): void {
        $navigation = $this->navigation->getNavigation(InicioPage::LANGUAGE);
        $items = $navigation['items'] ?? [];
        $ids = array_column($items, 'id');
        if (in_array($id, $ids, true)) {
            return;
        }
        $at = $before === null ? false : array_search($before, $ids, true);
        array_splice($items, $at === false ? count($items) : $at, 0, [
            ['id' => $id, 'title' => $title, 'uniqueId' => $pageId, 'url' => null, 'target' => null, 'children' => []],
        ]);
        $this->navigation->saveNavigation(['items' => $items] + $navigation, InicioPage::LANGUAGE);
    }
}
