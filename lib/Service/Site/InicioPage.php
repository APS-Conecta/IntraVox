<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Site;

use OCA\IntraVox\AppInfo\Application;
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
 * which it keeps, telling the administrators that a new version waits.
 */
final class InicioPage {

    public const ID = 'page-inicio';

    public function __construct(
        private IConfig $config,
        private IGroupManager $groups,
        private IManager $notifications,
    ) {
    }

    /**
     * Writes $json as «Inicio», unless an editor changed the page since the command last wrote it.
     *
     * @param Folder $folder «Inicio»'s page folder
     */
    public function write(Folder $folder, string $json): void {
        $existing = $folder->nodeExists('inicio.json') ? $folder->get('inicio.json') : null;
        if (!$existing instanceof File) {
            $folder->newFile('inicio.json', $json);
        } elseif (($content = $existing->getContent()) !== $json) {
            if (hash('sha256', $content) !== $this->config->getAppValue(Application::APP_ID, 'inicio_fingerprint')) {
                $this->offer($json);
                return;
            }
            PageFiles::retry(fn () => $existing->putContent($json));
        }
        $this->record('inicio_fingerprint', $json);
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
