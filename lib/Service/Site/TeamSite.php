<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\NavigationService;
use OCP\Files\Folder;

/**
 * The site command's teams (spec IntraVox#34, «The site command»): each declared
 * team, but the private unidades, gets a Team page in its own page folder and an
 * entry under «Equipos» in the navigation. A Team page that exists is never
 * written again and every other navigation entry is kept.
 */
final class TeamSite {

    /** The unidades that get no Team page and no navigation entry. */
    private const PRIVATE_UNIDADES = ['Dirección', 'Subdirección', 'Recursos Humanos'];

    /** The «Equipos» submenu title of each team kind. */
    private const KIND_TITLES = ['sector' => 'Sectores', 'programa' => 'Programas', 'unidad' => 'Unidades'];

    public function __construct(
        private NavigationService $navigation,
    ) {
    }

    /**
     * @param Folder $root the language folder
     * @param array $teams the facts' validated teams
     */
    public function apply(Folder $root, array $teams): void {
        $teams = array_filter($teams, fn (array $team): bool => !($team['kind'] === 'unidad' && in_array($team['name'], self::PRIVATE_UNIDADES, true)));
        foreach ($teams as $team) {
            $this->writePage($root, $team);
        }
        $this->addEntries($teams);
    }

    /** The Team page's uniqueId, from the team's stable id. */
    private function pageId(array $team): string {
        return 'page-equipo-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $team['id']);
    }

    /** Writes the Team page into its own folder unless the page is already there. */
    private function writePage(Folder $root, array $team): void {
        $id = $this->pageId($team);
        $folder = $root->nodeExists($id) ? $root->get($id) : $root->newFolder($id);
        if (!$folder instanceof Folder || $folder->nodeExists($id . '.json')) {
            return;
        }
        $folder->newFile($id . '.json', json_encode($this->page($id, $team), JSON_UNESCAPED_UNICODE));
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
                    ['type' => 'news', 'column' => 1, 'order' => 2, 'title' => 'Avisos del equipo', 'sourcePath' => 'Avisos/' . $team['name']],
                    ['type' => 'people', 'column' => 1, 'order' => 3, 'title' => 'Jefatura', 'selectionMode' => 'filter', 'filters' => [
                        ['fieldName' => 'role', 'operator' => 'equals', 'value' => $team['jefatura']],
                    ]],
                ],
            ]]],
        ];
    }

    /** Adds the missing team entries under «Equipos» and saves the navigation only when one was added. */
    private function addEntries(array $teams): void {
        $navigation = $this->navigation->getNavigation();
        $items = $this->withEntry($navigation['items'] ?? [], 'site-equipos', 'Equipos', function (array $kinds) use ($teams): array {
            foreach (self::KIND_TITLES as $kind => $title) {
                $kindTeams = array_filter($teams, fn (array $team): bool => $team['kind'] === $kind);
                if ($kindTeams === []) {
                    continue;
                }
                $kinds = $this->withEntry($kinds, 'site-equipos-' . $kind, $title, function (array $entries) use ($kindTeams): array {
                    foreach ($kindTeams as $team) {
                        $entries = $this->withEntry($entries, 'site-equipo-' . $team['id'], $team['name'], static fn (array $children): array => $children, $this->pageId($team));
                    }
                    return $entries;
                });
            }
            return $kinds;
        });
        if ($items !== ($navigation['items'] ?? [])) {
            $this->navigation->saveNavigation(['items' => $items] + $navigation);
        }
    }

    /** The entry with this id, found or appended, its children replaced by what $update makes of them. */
    private function withEntry(array $entries, string $id, string $title, callable $update, ?string $pageId = null): array {
        foreach ($entries as $i => $entry) {
            if (($entry['id'] ?? null) === $id) {
                $entries[$i]['children'] = $update($entry['children'] ?? []);
                return $entries;
            }
        }
        $entries[] = ['id' => $id, 'title' => $title, 'uniqueId' => $pageId, 'url' => null, 'target' => null, 'children' => $update([])];
        return $entries;
    }
}
