<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

/**
 * «Inicio» as the spec writes it (spec IntraVox#34, «Inicio» and «Which widget each page
 * uses»), from the facts' installed apps and Efemérides link alone, so the same facts give
 * the same page. What an app or the link would show is left out without it, and so is a
 * group or a section left with nothing. The order here is the page's, not the facts'.
 */
final class InicioLayout {

    /** Accesos: group => app id => [tile name, icon]. */
    private const TILES = [
        'Día a día' => [
            'files' => ['Archivos', 'folder'],
            'calendar' => ['Calendario', 'calendar'],
            'spreed' => ['Talk', 'chat'],
            'contacts' => ['Contactos', 'contacts'],
        ],
        'Clínica y gestión' => [
            'farmacia' => ['Farmacia', 'clipboard-check'],
            'epidemiologia' => ['Epidemiología', 'chart-line'],
            'estadistica' => ['Estadística', 'poll'],
            'territorio' => ['Territorio', 'earth'],
        ],
        'Personal' => [
            'recursos_humanos' => ['Recursos Humanos', 'account-group'],
            'ia' => ['IA', 'robot'],
        ],
    ];

    /** «Tu día»: app id => [dashboard widget id, block title]. */
    private const MY_DAY = [
        'calendar' => ['calendar', 'Mis próximas reuniones'],
        'spreed' => ['spreed', 'Mensajes sin leer'],
        'activity' => ['activity', 'Actividad reciente'],
        'recursos_humanos' => ['recursos_humanos-mis-dias', 'Mis días'],
    ];

    /**
     * @param array<int,string> $apps the installed apps' ids
     * @param string $efemerides the Efemérides calendar's public ICS link, or ''
     * @return array<int,array{columns:int,widgets:array<int,array<string,mixed>>}> the page's rows
     */
    public static function rows(array $apps, string $efemerides): array {
        $rows = [];
        $tiles = [];
        foreach (self::TILES as $group => $names) {
            foreach ($names as $app => [$name, $icon]) {
                if (in_array($app, $apps, true)) {
                    // A path below Nextcloud's root: the links block adds the instance's own address.
                    $tiles[] = ['text' => $name, 'url' => "/apps/{$app}/", 'icon' => $icon, 'target' => '_self', 'group' => $group];
                }
            }
        }
        if ($tiles !== []) {
            $rows[] = self::row([[['type' => 'links', 'title' => 'Accesos a las aplicaciones', 'layout' => 'row', 'columns' => 4, 'items' => $tiles]]]);
        }

        $mine = [];
        foreach (self::MY_DAY as $app => [$widgetId, $title]) {
            if (in_array($app, $apps, true)) {
                $mine[] = [self::app($widgetId, $title)];
            }
        }
        if ($mine !== []) {
            array_push($rows, self::section('Tu día', 'Solo tú ves esta fila.'), self::row($mine));
        }

        $avisos = [
            ['type' => 'news', 'title' => 'Avisos', 'sourcePath' => 'Avisos', 'limit' => 4, 'sortBy' => 'modified', 'sortOrder' => 'desc'],
            ['type' => 'links', 'layout' => 'list', 'columns' => 1, 'items' => [['text' => 'Ver todos los avisos', 'uniqueId' => 'page-avisos', 'url' => '', 'icon' => 'bullhorn']]],
        ];
        $reading = [];
        if (in_array('ia', $apps, true)) {
            $reading[] = self::app('ia-boletines', 'Boletines');
        }
        if ($efemerides !== '') {
            $reading[] = ['type' => 'calendar', 'title' => 'Efemérides de salud', 'externalIcsUrls' => [$efemerides], 'dateRange' => 'upcoming', 'limit' => 4, 'showTime' => false];
        }
        $metas = in_array('estadistica', $apps, true) ? [self::app('estadistica-metas', 'Metas sanitarias')] : [];
        array_push($rows, self::section('Del establecimiento', 'Lo mismo para todo el personal.'), self::row(array_values(array_filter([$avisos, $reading, $metas]))));
        return $rows;
    }

    private static function app(string $widgetId, string $title): array {
        return ['type' => 'app', 'widgetId' => $widgetId, 'title' => $title, 'count' => 3];
    }

    /** A section's heading and the line under it. */
    private static function section(string $heading, string $line): array {
        return self::row([[['type' => 'heading', 'level' => 2, 'content' => $heading], ['type' => 'text', 'content' => $line]]]);
    }

    /** A row of one column per list of widgets, each widget placed in its column and order. */
    private static function row(array $columns): array {
        $widgets = [];
        foreach ($columns as $column => $blocks) {
            foreach ($blocks as $order => $block) {
                $widgets[] = ['type' => $block['type'], 'column' => $column + 1, 'order' => $order + 1] + $block;
            }
        }
        return ['columns' => count($columns), 'widgets' => $widgets];
    }
}
