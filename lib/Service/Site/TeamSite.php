<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\AppInfo\Application;
use OCP\Files\Folder;
use OCP\IConfig;

/**
 * The site command's teams (spec IntraVox#34, «The site command»): each declared
 * team, but the private unidades, gets a Team page (TeamPage) and an entry under
 * «Equipos» (TeamMenu). «team_pages» holds the name and jefatura the command
 * last wrote for each stable id, so a page can follow a change of them.
 */
final class TeamSite {

    /** The unidades that get no Team page and no navigation entry. */
    private const PRIVATE_UNIDADES = ['Dirección', 'Subdirección', 'Recursos Humanos'];

    public function __construct(
        private TeamPage $pages,
        private TeamMenu $menu,
        private IConfig $config,
    ) {
    }

    /**
     * @param Folder $root the language folder
     * @param array $teams the facts' validated teams
     */
    public function apply(Folder $root, array $teams): void {
        $teams = array_filter($teams, fn (array $team): bool => !($team['kind'] === 'unidad' && in_array($team['name'], self::PRIVATE_UNIDADES, true)));
        $stored = $this->config->getAppValue(Application::APP_ID, 'team_pages', '[]');
        $written = json_decode($stored, true);
        foreach ($teams as $team) {
            $this->pages->write($root, $team, $written[$team['id']] ?? null);
            $written[$team['id']] = ['name' => $team['name'], 'jefatura' => $team['jefatura']];
        }
        $record = json_encode($written, JSON_UNESCAPED_UNICODE);
        if ($record !== $stored) {
            $this->config->setAppValue(Application::APP_ID, 'team_pages', $record);
        }
        $this->menu->sync($teams);
    }
}
