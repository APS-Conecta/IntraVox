<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\Media\PageMediaService;
use OCA\IntraVox\Service\Write\PageFiles;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Notification\IManager;

/**
 * «Inicio»'s page file on a run of the site command (spec IntraVox#34, «The site
 * command»). «inicio_fingerprint», the hash of the «Inicio» the command last
 * wrote, tells an untouched page, which a run replaces, from an edited one,
 * which it keeps, telling the administrators that a new version waits. Before
 * the first run the page is gestion-aio's loose file, kept when an editor changed it.
 */
final class InicioPage {

    public const ID = 'page-inicio';

    public function __construct(
        private IConfig $config,
        private IGroupManager $groups,
        private IManager $notifications,
        private PageMediaService $media,
    ) {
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
                if ($content === $json) {
                    return;
                }
                $kept = hash('sha256', $content) !== $this->config->getAppValue(Application::APP_ID, 'inicio_fingerprint');
                if (!$kept) {
                    $existing->putContent($json);
                }
            });
            if ($kept) {
                $this->offer($json);
                return;
            }
        }
        $this->record('inicio_fingerprint', $json);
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
     * Tells every administrator that a new «Inicio» waits, once per version:
     * one the command already wrote, or already announced, is not new.
     */
    private function offer(string $json): void {
        $version = hash('sha256', $json);
        $known = [
            $this->config->getAppValue(Application::APP_ID, 'inicio_fingerprint'),
            $this->config->getAppValue(Application::APP_ID, 'inicio_offered'),
        ];
        if (in_array($version, $known, true)) {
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

    private function record(string $key, string $content): void {
        $hash = hash('sha256', $content);
        if ($this->config->getAppValue(Application::APP_ID, $key) !== $hash) {
            $this->config->setAppValue(Application::APP_ID, $key, $hash);
        }
    }
}
