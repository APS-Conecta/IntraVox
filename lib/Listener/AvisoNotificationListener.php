<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Listener;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Event\PageSavedEvent;
use OCA\IntraVox\Service\PermissionService;
use OCA\IntraVox\Service\Publication\PublicationStateService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;

/**
 * A page under «Avisos/Establecimiento» notifies, once, every account that can read the
 * storage root, at the first save that leaves it published; the person who makes that save
 * is left out. Pages elsewhere notify nobody.
 */
class AvisoNotificationListener implements IEventListener {
    /** The parent path of an establishment aviso: the language folder, then «Avisos/Establecimiento». */
    private const PARENT_PATH_PATTERN = '#^[a-z]{2}(_[A-Za-z]+)?/Avisos/Establecimiento$#';

    public function __construct(
        private IManager $notifications,
        private IUserManager $users,
        private PermissionService $permissions,
        private IAppConfig $appConfig,
        private PublicationStateService $publication,
    ) {}

    /** The app config key that records an aviso has notified. Hashed: a key holds 64 characters and a uniqueId has no limit. */
    public static function markKey(string $uniqueId): string {
        return 'aviso_notified_' . md5($uniqueId);
    }

    public function handle(Event $event): void {
        if (!$event instanceof PageSavedEvent || !preg_match(self::PARENT_PATH_PATTERN, (string)$event->parentPath)) {
            return;
        }
        $mark = self::markKey($event->uniqueId);
        if ($this->appConfig->getValueString(Application::APP_ID, $mark, '', true) !== ''
            || $this->publication->effectivePublishState(['status' => $event->status, 'fileId' => $event->fileId]) !== 'published') {
            return;
        }
        $this->appConfig->setValueString(Application::APP_ID, $mark, 'yes', true);

        $this->users->callForAllUsers(function (IUser $user) use ($event): void {
            $uid = $user->getUID();
            if ($uid === $event->actorUid || !$this->permissions->canRead('', $uid)) {
                return;
            }
            $notification = $this->notifications->createNotification();
            $notification->setApp(Application::APP_ID)
                ->setUser($uid)
                ->setDateTime(new \DateTime())
                ->setObject('aviso', $event->uniqueId)
                ->setSubject('aviso', ['title' => $event->title]);
            $this->notifications->notify($notification);
        });
    }
}
