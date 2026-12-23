<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\Cache\PageCacheInvalidator;
use OCP\Files\Folder;

/**
 * The three fixed pages of the site command (spec IntraVox#34, «The site command»):
 * «Protocolos y normativa», «Directorio» and «Ayuda», each with its menu entry. Each is
 * written only when missing, so what staff edit is never overwritten.
 */
final class FixedPages {

    /** The shared folder of protocols, which gestion-aio makes. */
    private const PROTOCOLS = 'Protocolos y normativa';

    private const MANUAL = 'https://aps-conecta.github.io/documentation/usuario/';

    public function __construct(
        private SitePages $pages,
        private PageCacheInvalidator $cacheInvalidator,
    ) {
    }

    /**
     * @param Folder $root the language folder
     * @param array $teams the facts' teams
     * @param array{categories: array<int,string>, serviceAccounts: string} $directory the facts' groups
     */
    public function apply(Folder $root, array $teams, array $directory): void {
        $changed = false;
        foreach ([
            [self::PROTOCOLS, 'page-protocolos', self::PROTOCOLS, $this->protocols()],
            ['Directorio', 'page-directorio', 'Directorio del personal', $this->directory($directory)],
            ['Ayuda', 'page-ayuda', 'Ayuda', $this->help($teams)],
        ] as [$name, $id, $title, $widgets]) {
            $folder = $this->pages->folder($root, $name);
            $page = ['uniqueId' => $id, 'title' => $title, 'layout' => ['rows' => [['columns' => 1, 'widgets' => $widgets]]]];
            if ($folder !== null && $this->pages->write($folder, $name, $page)) {
                // Right after the page: a run that stops later does not find it missing again.
                $this->pages->addMenuEntry('site-' . substr($id, strlen('page-')), $name, $id);
                $changed = true;
            }
        }
        if ($changed) {
            $this->cacheInvalidator->invalidate();
        }
    }

    private function protocols(): array {
        return [
            ['type' => 'file-story', 'column' => 1, 'order' => 1, 'config' => ['folderPath' => self::PROTOCOLS, 'mode' => 'list']],
        ];
    }

    /** Everyone but the service accounts, filtered by the named categories only. */
    private function directory(array $directory): array {
        return [[
            'type' => 'people', 'column' => 1, 'order' => 1, 'title' => '', 'layout' => 'list', 'limit' => 50,
            'selectionMode' => 'filter',
            'filters' => [['fieldName' => 'group', 'operator' => 'not_in', 'values' => [$directory['serviceAccounts']]]],
            'showFields' => ['avatar' => true, 'displayName' => true, 'role' => true, 'email' => true, 'department' => false],
            'viewerFilters' => [
                'enabled' => true,
                'facets' => [['field' => 'group', 'label' => 'Categoría', 'values' => $directory['categories']]],
                'searchFields' => ['displayName', 'role', 'email'],
                'searchEnabled' => true,
                'layout' => 'top',
            ],
        ]];
    }

    /** How to use the intranet. The unidades are the install's: the page is not rewritten. */
    private function help(array $teams): array {
        $units = [];
        foreach (TeamSite::publicTeams($teams) as $team) {
            if ($team['kind'] === 'unidad') {
                $units[] = htmlspecialchars($team['name']);
            }
        }
        $last = array_pop($units);
        $installed = match (true) {
            $last === null => '',
            $units === [] => " Al instalar la intranet, la unidad era {$last}.",
            default => ' Al instalar la intranet, las unidades eran ' . implode(', ', $units) . " y {$last}.",
        };
        $sections = [
            'Publicar un aviso' => 'Abre «Estructura de páginas», despliega «Avisos» y elige la página de tu equipo. '
                . 'Las jefaturas y la Dirección también pueden elegir «Establecimiento»: ese aviso se notifica a todo el personal. '
                . 'En «Acciones», elige «Página nueva», luego «A partir de una plantilla» y «Aviso», escribe el título y pulsa «Crear». '
                . 'El aviso se abre en edición, como borrador: escríbelo y, para publicarlo, pulsa «Borrador» (queda en «Publicada») y «Guardar». '
                . 'Si lo guardaste como borrador, pulsa antes «Editar página».',
            'Editar una página' => 'Abre la página, pulsa «Editar página», haz tus cambios y pulsa «Guardar». '
                . 'Mientras la editas, nadie más puede hacerlo.',
            'Carpetas compartidas' => 'En «Archivos», lees, escribes, borras y compartes '
                . 'en la carpeta de cada sector, de cada programa y de cada unidad, en «' . self::PROTOCOLS . '» y en «Intranet», '
                . 'donde están las páginas de esta intranet.' . $installed . ' Las carpetas Dirección y Subdirección son del equipo directivo: '
                . 'solo las ven el Director/a del establecimiento, el Subdirector/a Médico o Jefe Técnico y el Secretario/a de Dirección.'
                . ' La carpeta Recursos Humanos, si existe, también es restringida.'
                . ' En «Intranet», solo las jefaturas y la Dirección cambian «Inicio», los avisos del establecimiento y el menú.',
            'Manual' => '<a href="' . self::MANUAL . 'index.html">Manual de usuario</a> · '
                . '<a href="' . self::MANUAL . 'inicio.html">La intranet</a> · '
                . '<a href="' . self::MANUAL . 'archivos/index.html">Archivos</a>',
            '¿A quién preguntar?' => 'Pregunta a quienes administran la plataforma en tu establecimiento.',
        ];
        $widgets = [];
        foreach ($sections as $heading => $text) {
            $widgets[] = ['type' => 'heading', 'column' => 1, 'order' => count($widgets) + 1, 'level' => 2, 'content' => $heading];
            $widgets[] = ['type' => 'text', 'column' => 1, 'order' => count($widgets) + 1, 'content' => $text];
        }
        return $widgets;
    }
}
