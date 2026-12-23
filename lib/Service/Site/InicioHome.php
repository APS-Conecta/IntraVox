<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\Service\Cache\PageCacheInvalidator;
use OCA\IntraVox\Service\Folder\FolderContext;
use OCA\IntraVox\Service\Homepage\HomepageResolverService;
use OCA\IntraVox\Service\HomepageService;
use OCA\IntraVox\Service\NavigationService;
use OCA\IntraVox\Service\Write\PageFiles;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IConfig;

/**
 * The site command's homepage (spec IntraVox#34, «The site command»): the first
 * run makes «Inicio» the homepage and takes over the loose «Inicio» file
 * gestion-aio wrote at the language root. A run is a first one while that file
 * is there or no homepage is chosen, so a homepage chosen later is kept.
 */
final class InicioHome {

    public function __construct(
        private HomepageResolverService $resolver,
        private HomepageService $pointer,
        private NavigationService $navigation,
        private FolderContext $folders,
        private IConfig $config,
        private PageCacheInvalidator $cacheInvalidator,
    ) {
    }

    /**
     * Call once «Inicio» is written: the loose file is removed last, so a run
     * that stops before that is taken up again by the next one.
     *
     * @param Folder $root the language folder
     */
    public function apply(Folder $root, string $inicioId): void {
        $loose = $root->nodeExists('home.json') ? $root->get('home.json') : null;
        if ($loose instanceof File || $this->pointer->getHomepageUniqueId($this->folders->userLanguage()) === null) {
            $this->resolver->setHomepage($inicioId);
        }
        if (!$loose instanceof File) {
            return;
        }
        $content = $loose->getContent();
        $this->config->setAppValue('intravox', 'inicio_baseline', $content);
        $looseId = json_decode($content, true)['uniqueId'] ?? null;
        if (is_string($looseId)) {
            $this->repointMenu($looseId, $inicioId);
        }
        PageFiles::retry(fn () => $loose->delete());
        $this->cacheInvalidator->invalidate();
    }

    /** Points every menu entry of the page $from at the page $to. */
    private function repointMenu(string $from, string $to): void {
        $navigation = $this->navigation->getNavigation();
        $items = $navigation['items'] ?? [];
        array_walk_recursive($items, function (mixed &$value, int|string $key) use ($from, $to): void {
            if ($key === 'uniqueId' && $value === $from) {
                $value = $to;
            }
        });
        if ($items !== ($navigation['items'] ?? [])) {
            $this->navigation->saveNavigation(['items' => $items] + $navigation);
        }
    }
}
