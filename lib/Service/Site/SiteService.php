<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\Folder\FolderContext;
use OCA\IntraVox\Service\Maintenance\PageMaintenanceService;
use OCP\IConfig;

/**
 * The site command's engine (spec IntraVox#34, «The site command»): what
 * gestion-aio's welcome step used to write by hand into the storage root,
 * written by the app that owns the pages. It reads the whole facts shape,
 * builds «Inicio» for InicioPage to write into its own page folder, hands the
 * homepage to InicioHome, the teams to TeamSite and the
 * fixed pages to FixedPages; every page of the language then has its row in the
 * page index. A run with the same facts writes nothing. Everything goes to
 * InicioPage::LANGUAGE, whatever language the occ user has.
 */
final class SiteService {

    /** The app config key of the site header: the establishment's name and line, as JSON. */
    public const HEADER_KEY = 'site_header';

    /** The app config key of the Efemérides calendar's public link, '' without one: the health-days block reads it alone. */
    public const EFEMERIDES_KEY = 'site_efemerides';

    public function __construct(
        private FolderContext $folders,
        private InicioPage $page,
        private TeamSite $teams,
        private FixedPages $fixedPages,
        private InicioHome $home,
        private IConfig $config,
        private PageMaintenanceService $maintenance,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the facts are invalid, naming the field
     */
    public function apply(string $factsPath): void {
        $facts = $this->readFacts($factsPath);
        $root = $this->folders->writeLanguageFolder(InicioPage::LANGUAGE);
        /** @var \OCP\Files\Folder $inicio */
        $inicio = $root->nodeExists('inicio') ? $root->get('inicio') : $root->newFolder('inicio');
        $json = json_encode($this->inicioPage($facts), JSON_UNESCAPED_UNICODE);
        $this->page->write($inicio, $json, $root);
        $this->home->apply($root, InicioPage::ID);
        $this->teams->apply($root, $facts['teams']);
        // After the teams: the menu reads Avisos, Equipos, then the fixed pages.
        $this->fixedPages->apply($root, $facts['teams'], $facts['directory']);
        // The page list reads the index once the language has a row: every page needs one.
        $this->maintenance->indexStale($root);
        $this->writeHeader($facts['establishment']);
        $this->store(self::EFEMERIDES_KEY, $facts['efemerides'] ?? '');
    }

    /** The site header every page shows (spec IntraVox#34, «Site header»), written only when it changes. */
    private function writeHeader(array $establishment): void {
        $this->store(self::HEADER_KEY, json_encode(['name' => $establishment['name'], 'line' => $this->line($establishment)], JSON_UNESCAPED_UNICODE));
    }

    private function store(string $key, string $value): void {
        if ($this->config->getAppValue(Application::APP_ID, $key, '') !== $value) {
            $this->config->setAppValue(Application::APP_ID, $key, $value);
        }
    }

    /** «comuna · servicio de salud». */
    private function line(array $establishment): string {
        return $establishment['comuna'] . ' · ' . $establishment['servicio'];
    }

    /**
     * Read the facts and validate the whole shape, naming the first field that is missing or
     * malformed. «efemerides» (the public ICS link of the Efemérides calendar) and each team's
     * «folder» are optional strings; a missing or empty folder is returned as the team's name.
     * @return array the facts
     */
    private function readFacts(string $factsPath): array {
        $raw = is_readable($factsPath) ? file_get_contents($factsPath) : false;
        if ($raw === false) {
            throw new \InvalidArgumentException("Failed to read: {$factsPath}");
        }
        $facts = json_decode($raw, true);
        if (!is_array($facts)) {
            throw new \InvalidArgumentException("Not valid JSON: {$factsPath}");
        }
        $establishment = $this->needArray($facts, 'establishment', 'establishment');
        foreach (['name', 'comuna', 'servicio'] as $field) {
            $this->needString($establishment, $field, "establishment.{$field}");
        }
        foreach ($this->needArray($facts, 'teams', 'teams') as $i => $team) {
            if (!is_array($team)) {
                throw new \InvalidArgumentException("Missing field: teams[{$i}]");
            }
            foreach (['id', 'kind', 'name', 'jefatura'] as $field) {
                $this->needString($team, $field, "teams[{$i}].{$field}");
            }
            if (!in_array($team['kind'], ['sector', 'programa', 'unidad'], true)) {
                throw new \InvalidArgumentException("Invalid field: teams[{$i}].kind");
            }
            if (array_key_exists('folder', $team) && !is_string($team['folder'])) {
                throw new \InvalidArgumentException("Invalid field: teams[{$i}].folder");
            }
            // The one place the default lives: every reader of the facts gets a folder.
            $facts['teams'][$i]['folder'] = ($team['folder'] ?? '') === '' ? $team['name'] : $team['folder'];
        }
        if (array_filter($this->needArray($facts, 'apps', 'apps'), 'is_string') !== $this->needArray($facts, 'apps', 'apps')) {
            throw new \InvalidArgumentException('Invalid field: apps');
        }
        if (array_key_exists('efemerides', $facts) && !is_string($facts['efemerides'])) {
            throw new \InvalidArgumentException('Invalid field: efemerides');
        }
        $directory = $this->needArray($facts, 'directory', 'directory');
        $categories = $this->needArray($directory, 'categories', 'directory.categories');
        if ($categories === [] || array_filter($categories, 'is_string') !== $categories) {
            throw new \InvalidArgumentException('Invalid field: directory.categories');
        }
        $this->needString($directory, 'serviceAccounts', 'directory.serviceAccounts');
        return $facts;
    }

    /** «Inicio»: its fixed id and title, and the blocks InicioLayout takes from the facts. */
    private function inicioPage(array $facts): array {
        return [
            'uniqueId' => InicioPage::ID,
            'title' => 'Inicio',
            'layout' => ['rows' => InicioLayout::rows($facts['apps'], $facts['efemerides'] ?? '')],
        ];
    }

    private function needArray(array $data, string $key, string $name): array {
        if (!is_array($data[$key] ?? null)) {
            throw new \InvalidArgumentException("Missing field: {$name}");
        }
        return $data[$key];
    }

    private function needString(array $data, string $key, string $name): void {
        if (!is_string($data[$key] ?? null)) {
            throw new \InvalidArgumentException("Missing field: {$name}");
        }
    }
}
