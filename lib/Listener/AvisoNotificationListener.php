<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Listener;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Event\PageCreatedEvent;
use OCA\IntraVox\Service\PermissionService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;

/**
 * A new page under «Avisos/Establecimiento» notifies every account that can read the
 * storage root, except its author. Pages created elsewhere, and edits, notify nobody.
 *
 * @template-implements IEventListener<PageCreatedEvent>
 */
class AvisoNotificationListener implements IEventListener {
    /** The parent path of an establishment aviso: the language folder, then «Avisos/Establecimiento». */
    private const PARENT_PATH_PATTERN = '#^[a-z]{2}(_[A-Za-z]+)?/Avisos/Establecimiento$#';

    public function __construct(
        private IManager $notifications,
        private IUserManager $users,
        private PermissionService $permissions,
    ) {}

    public function handle(Event $event): void {
        if (!$event instanceof PageCreatedEvent || !preg_match(self::PARENT_PATH_PATTERN, $event->parentPath)) {
            return;
        }

        $this->users->callForAllUsers(function (IUser $user) use ($event): void {
            $uid = $user->getUID();
            if ($uid === $event->authorUid || !$this->permissions->canRead('', $uid)) {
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
