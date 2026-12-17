<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\Folder\FolderContext;
use OCA\IntraVox\Service\Homepage\HomepageResolverService;
use OCP\Files\File;
use OCP\IConfig;

/**
 * The site command's engine (spec IntraVox#34, «The site command»): what
 * gestion-aio's welcome step used to write by hand into the storage root,
 * written by the app that owns the pages. This slice reads the whole facts
 * shape, uses the establishment, writes «Inicio» into its own page folder,
 * points the homepage at it, removes the loose «Inicio» file gestion-aio
 * wrote before this command existed and records its content's fingerprint as
 * the first baseline; ticket #42 reads «inicio_fingerprint» to tell an
 * untouched «Inicio» from an edited one. A run with the same facts writes
 * nothing: the page's content is compared, the fingerprints are only stored
 * when they change, and the resolver's already-home short-circuit holds the
 * pointer. The command runs under an occ user whose language is the content
 * language (es, suite ADR-0014), so the page and the pointer land in the same
 * language folder.
 */
final class SiteService {

    private const INICIO_ID = 'page-inicio';

    public function __construct(
        private FolderContext $folders,
        private HomepageResolverService $homepage,
        private IConfig $config,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the facts are invalid, naming the field
     */
    public function apply(string $factsPath): void {
        $facts = $this->readFacts($factsPath);
        $root = $this->folders->languageFolder();
        $inicio = $root->nodeExists('inicio') ? $root->get('inicio') : $root->newFolder('inicio');
        $json = json_encode($this->inicioPage($facts['establishment']), JSON_UNESCAPED_UNICODE);
        $existing = $inicio->nodeExists('inicio.json') ? $inicio->get('inicio.json') : null;
        if (!$existing instanceof File) {
            $inicio->newFile('inicio.json', $json);
        } elseif ($existing->getContent() !== $json) {
            $existing->putContent($json);
        }
        $this->record('inicio_fingerprint', $json);
        if ($root->nodeExists('home.json') && ($loose = $root->get('home.json')) instanceof File) {
            // The loose «Inicio» file gestion-aio's welcome step wrote: its
            // content is the first baseline the run records.
            $this->record('inicio_baseline', $loose->getContent());
            $loose->delete();
        }
        $this->homepage->setHomepage(self::INICIO_ID);
    }

    /**
     * Read the facts and validate the whole shape, naming the first field
     * that is missing or malformed. Only the establishment is used by this
     * slice; teams and apps are validated for the later tickets that use them.
     *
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
        }
        if (array_filter($this->needArray($facts, 'apps', 'apps'), 'is_string') !== $this->needArray($facts, 'apps', 'apps')) {
            throw new \InvalidArgumentException('Invalid field: apps');
        }
        return $facts;
    }

    /**
     * «Inicio» as the spec writes it: the title, the establishment's name as
     * its heading, «comuna · servicio de salud» as the line under it.
     */
    private function inicioPage(array $establishment): array {
        return [
            'uniqueId' => self::INICIO_ID,
            'title' => 'Inicio',
            'layout' => ['rows' => [[
                'columns' => 1,
                'widgets' => [
                    ['type' => 'heading', 'column' => 1, 'order' => 1, 'level' => 2, 'content' => $establishment['name']],
                    ['type' => 'text', 'column' => 1, 'order' => 2, 'content' => $establishment['comuna'] . ' · ' . $establishment['servicio']],
                ],
            ]]],
        ];
    }

    private function record(string $key, string $content): void {
        $hash = hash('sha256', $content);
        if ($this->config->getAppValue('intravox', $key) !== $hash) {
            $this->config->setAppValue('intravox', $key, $hash);
        }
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
