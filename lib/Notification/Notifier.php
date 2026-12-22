<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Notification;

use OCA\IntraVox\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/** Renders the establishment aviso notification: its title, linking to the aviso. */
class Notifier implements INotifier {
    public function __construct(private IURLGenerator $urls) {}

    public function getID(): string {
        return Application::APP_ID;
    }

    public function getName(): string {
        return 'IntraVox';
    }

    public function prepare(INotification $notification, string $languageCode): INotification {
        if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== 'aviso') {
            throw new UnknownNotificationException();
        }

        // The product text is Spanish: the suite's content language (CONTEXT.md).
        $notification->setParsedSubject('Nuevo aviso del establecimiento: ' . $notification->getSubjectParameters()['title'])
            ->setLink($this->urls->linkToRouteAbsolute('intravox.page.showByUniqueId', ['uniqueId' => $notification->getObjectId()]));

        return $notification;
    }
}
