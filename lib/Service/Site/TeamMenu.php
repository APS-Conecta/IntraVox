<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\NavigationService;

/**
 * The team entries under «Equipos» in the navigation. They are the site
 * command's: they follow the team's name and kind, and leave the menu with
 * their team. Every other entry is the editors' and is kept.
 */
final class TeamMenu {

    /** The «Equipos» submenu title of each team kind. */
    private const KIND_TITLES = ['sector' => 'Sectores', 'programa' => 'Programas', 'unidad' => 'Unidades'];

    public function __construct(
        private NavigationService $navigation,
    ) {
    }

    /** The team's navigation entry id, from the team's stable id. */
    private function entryId(array $team): string {
        return 'site-equipo-' . $team['id'];
    }

    /** Brings the team entries up to date with the teams, adds the missing ones under «Equipos», and saves the navigation only when it changed. */
    public function sync(array $teams): void {
        $navigation = $this->navigation->getNavigation();
        $moved = [];
        $missing = array_combine(array_map($this->entryId(...), $teams), $teams);
        $current = $this->followTeams($navigation['items'] ?? [], $missing, null, $moved, $missing);
        $items = $this->withEntry($current, 'site-equipos', 'Equipos', function (array $kinds) use ($missing, $moved): array {
            foreach (self::KIND_TITLES as $kind => $title) {
                $kindTeams = array_filter($missing, fn (array $team): bool => $team['kind'] === $kind);
                if ($kindTeams === []) {
                    continue;
                }
                $kinds = $this->withEntry($kinds, 'site-equipos-' . $kind, $title, function (array $entries) use ($kindTeams, $moved): array {
                    foreach ($kindTeams as $team) {
                        $id = $this->entryId($team);
                        if (isset($moved[$id])) {
                            $entries[] = $moved[$id];
                        }
                        $entries = $this->withEntry($entries, $id, $team['name'], static fn (array $children): array => $children, TeamPage::id($team));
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

    /**
     * The entries with each team entry, wherever it is, renamed after its team. A team entry
     * with no team is dropped; one under another kind's group is taken out into $moved, without
     * its children. What was under either takes its place; an empty kind group is dropped.
     *
     * @param array<string,array> $teams the teams by their entry id
     * @param ?string $kind the kind whose group holds $entries
     * @param array<string,mixed> $moved entries by id
     * @param array<string,array> $missing the teams by entry id, less those whose entry stays where it is
     */
    private function followTeams(array $entries, array $teams, ?string $kind, array &$moved, array &$missing): array {
        $kept = [];
        foreach ($entries as $entry) {
            $id = (string)($entry['id'] ?? '');
            $group = str_starts_with($id, 'site-equipos-') ? substr($id, strlen('site-equipos-')) : null;
            $children = $entry['children'] ?? [];
            if ($children !== []) {
                $entry['children'] = $this->followTeams($children, $teams, $group, $moved, $missing);
            }
            if ($group !== null && ($entry['children'] ?? []) === []) {
                continue;
            }
            if (str_starts_with($id, 'site-equipo-')) {
                if (!isset($teams[$id])) {
                    array_push($kept, ...($entry['children'] ?? []));
                    continue;
                }
                $entry['title'] = $teams[$id]['name'];
                if ($kind !== null && $kind !== $teams[$id]['kind']) {
                    // Without its children: the menu drops a fourth level on save.
                    $moved[$id] = ['children' => []] + $entry;
                    array_push($kept, ...($entry['children'] ?? []));
                    continue;
                }
                unset($missing[$id]);
            }
            $kept[] = $entry;
        }
        return $kept;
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
