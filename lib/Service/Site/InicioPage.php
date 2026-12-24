<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\Cache\PageCacheInvalidator;
use OCA\IntraVox\Service\Folder\FolderContext;
use OCA\IntraVox\Service\Media\PageMediaService;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Service\Version\PageVersionService;
use OCA\IntraVox\Service\Write\PageFiles;
use OCA\IntraVox\Service\Write\PageProtectionService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Notification\IManager;

/**
 * «Inicio»'s page file on a run of the site command (spec IntraVox#34, «The site
 * command»). «inicio_fingerprint», the hash of the «Inicio» the command last
 * wrote, tells an untouched page, which a run replaces, from an edited one,
 * which it keeps, keeping the new version and telling the administrators that it
 * waits; an administrator adopts it in one action. Before
 * the first run the page is gestion-aio's loose file, kept when an editor changed it.
 */
class InicioPage {

    public const ID = 'page-inicio';

    /** The language the site command writes in, whoever runs it (suite ADR-0014). */
    public const LANGUAGE = 'es';

    /** The waiting «Inicio», a lazy app config value: a whole page, read only when asked for. */
    private const WAITING = 'inicio_waiting';

    public function __construct(
        private IConfig $config,
        private IAppConfig $appConfig,
        private IGroupManager $groups,
        private IManager $notifications,
        private PageMediaService $media,
        private FolderContext $folders,
        private PageVersionService $versions,
        private PageIndexService $pageIndex,
        private PageCacheInvalidator $cacheInvalidator,
    ) {
    }

    /** Whether a newer «Inicio» than the one on the site waits to be adopted. */
    public function waits(): bool {
        return $this->appConfig->getValueString(Application::APP_ID, self::WAITING, '', lazy: true) !== '';
    }

    /**
     * Replaces «Inicio» with the waiting one, the old one kept in the page's versions.
     * The adopted page counts as untouched. False when nothing waits.
     *
     * @throws \RuntimeException when the page is missing or the old one cannot be kept
     */
    public function adopt(): bool {
        $json = $this->appConfig->getValueString(Application::APP_ID, self::WAITING, '', lazy: true);
        if ($json === '') {
            return false;
        }
        $root = $this->folders->languageFolderByCode(self::LANGUAGE);
        $folder = $root?->nodeExists('inicio') ? $root->get('inicio') : null;
        $noPage = '«Inicio» has no page file to replace.';
        if (!$folder instanceof Folder) {
            throw new \RuntimeException($noPage);
        }
        $file = null;
        // A new node and version on each try: an editor can save while a lock makes the write
        // wait, and the version is named by the node's mtime.
        PageFiles::retry(function () use ($folder, $json, $noPage, &$file): void {
            $file = $folder->nodeExists('inicio.json') ? $folder->get('inicio.json') : null;
            if (!$file instanceof File) {
                throw new \RuntimeException($noPage);
            }
            if (!$this->versions->keepVersion($file)) {
                throw new \RuntimeException('The old «Inicio» could not be kept as a version, so it was not replaced.');
            }
            $file->putContent(self::carryWall($json, $file->getContent()));
        });
        $this->record('inicio_fingerprint', $json);
        $this->forgetWaiting();
        /** @var File $file the node of the try that wrote */
        // indexPage() would also add a row, and one row hides the pages without one.
        if ($this->pageIndex->getPage(self::ID, self::LANGUAGE) !== null) {
            $this->pageIndex->indexPage(json_decode($json, true), self::LANGUAGE, $folder->getPath(), $file->getId(), $folder->getId());
        }
        $this->cacheInvalidator->invalidate();
        return true;
    }

    /**
     * Writes $json as «Inicio», unless an editor changed the page since the command last wrote it,
     * or, on the first run, since gestion-aio last wrote its loose file.
     *
     * @param Folder $folder «Inicio»'s page folder
     * @param Folder $root the language folder
     */
    public function write(Folder $folder, string $json, Folder $root): void {
        $existing = $folder->nodeExists('inicio.json') ? $folder->get('inicio.json') : null;
        if (!$existing instanceof File) {
            $edited = $this->editedLoosePage($root);
            if ($edited !== null) {
                PageFiles::create($folder, 'inicio.json', ['uniqueId' => self::ID] + $edited);
                // The homepage's pictures sit at the language root; «Inicio» reads its own folder.
                $this->media->copyPageMedia($root, $folder, 'Site command');
                $this->offer($json);
                return;
            }
            $folder->newFile('inicio.json', $json);
        } else {
            $kept = false;
            // Read on each try: an editor can save while a lock makes the write wait.
            PageFiles::retry(function () use ($existing, $json, &$kept): void {
                $content = $existing->getContent();
                $next = self::carryWall($json, $content);
                if ($content === $next) {
                    return;
                }
                $kept = hash('sha256', self::withoutWall($content)) !== $this->config->getAppValue(Application::APP_ID, 'inicio_fingerprint');
                if (!$kept) {
                    $existing->putContent($next);
                }
            });
            if ($kept) {
                $this->offer($json);
                return;
            }
        }
        $this->record('inicio_fingerprint', $json);
        $this->forgetWaiting();
    }

    /** $json as it replaces $current: the wall mark belongs to the page, not to its content. */
    private static function carryWall(string $json, string $current): string {
        if (!PageProtectionService::isProtected((array)json_decode($current, true))) {
            return $json;
        }
        return (string)json_encode(['protected' => true] + json_decode($json, true), JSON_UNESCAPED_UNICODE);
    }

    /** $content without the wall mark, in the command's form, to compare with its fingerprint. */
    private static function withoutWall(string $content): string {
        $page = (array)json_decode($content, true);
        if (!PageProtectionService::isProtected($page)) {
            return $content;
        }
        unset($page['protected']);
        return (string)json_encode($page, JSON_UNESCAPED_UNICODE);
    }

    /**
     * The page in gestion-aio's loose file, when an editor changed it: a save re-encodes the file,
     * losing the one-space indent and final newline gestion-aio writes.
     */
    private function editedLoosePage(Folder $root): ?array {
        $loose = $root->nodeExists('home.json') ? $root->get('home.json') : null;
        if (!$loose instanceof File) {
            return null;
        }
        $content = $loose->getContent();
        if (str_starts_with($content, "{\n \"") && str_ends_with($content, "\n")) {
            return null;
        }
        $page = json_decode($content, true);
        return is_array($page) ? $page : null;
    }

    /**
     * Keeps $json as the waiting «Inicio» and tells every administrator, once per
     * version. A version the command already wrote is not new: nothing waits.
     */
    private function offer(string $json): void {
        $version = hash('sha256', $json);
        if ($version === $this->config->getAppValue(Application::APP_ID, 'inicio_fingerprint')) {
            $this->forgetWaiting();
            return;
        }
        $this->appConfig->setValueString(Application::APP_ID, self::WAITING, $json, lazy: true);
        if ($version === $this->config->getAppValue(Application::APP_ID, 'inicio_offered')) {
            return;
        }
        foreach ($this->groups->get('admin')->getUsers() as $admin) {
            $notification = $this->notifications->createNotification();
            $notification->setApp(Application::APP_ID)
                ->setUser($admin->getUID())
                ->setDateTime(new \DateTime())
                ->setObject('inicio', $version)
                ->setSubject('inicio');
            $this->notifications->notify($notification);
        }
        $this->record('inicio_offered', $json);
    }

    /** Drops the waiting «Inicio» and the notifications that announce it. */
    private function forgetWaiting(): void {
        if (!$this->waits()) {
            return;
        }
        $this->appConfig->deleteKey(Application::APP_ID, self::WAITING);
        // A version that waits a second time is announced again.
        $this->config->deleteAppValue(Application::APP_ID, 'inicio_offered');
        $notification = $this->notifications->createNotification();
        $notification->setApp(Application::APP_ID)->setSubject('inicio');
        $this->notifications->markProcessed($notification);
    }

    private function record(string $key, string $content): void {
        $hash = hash('sha256', $content);
        if ($this->config->getAppValue(Application::APP_ID, $key) !== $hash) {
            $this->config->setAppValue(Application::APP_ID, $key, $hash);
        }
    }
}
