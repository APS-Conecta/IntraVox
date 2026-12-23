<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Tests\Unit\Listener;

use OCA\IntraVox\Event\PageCreatedEvent;
use OCA\IntraVox\Event\PageSavedEvent;
use OCA\IntraVox\Listener\AvisoNotificationListener;
use OCA\IntraVox\Service\PermissionService;
use OCA\IntraVox\Service\Publication\PublicationStateService;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

class AvisoNotificationListenerTest extends TestCase {
    private const PARENT = 'es/Avisos/Establecimiento';

    /** @var list<string> the uid of each notification sent */
    private array $notified = [];
    private AvisoNotificationListener $listener;
    /** The state the publication service answers with; the stored status when null. */
    private ?string $state = null;

    protected function setUp(): void {
        parent::setUp();
        $this->notified = [];
        $this->state = null;

        $notifications = $this->createMock(IManager::class);
        $addressee = '';
        $notifications->method('createNotification')->willReturnCallback(function () use (&$addressee): INotification {
            $notification = $this->createMock(INotification::class);
            foreach (['setApp', 'setDateTime', 'setObject', 'setSubject'] as $setter) {
                $notification->method($setter)->willReturnSelf();
            }
            $notification->method('setUser')->willReturnCallback(function (string $uid) use (&$addressee, $notification): INotification {
                $addressee = $uid;
                return $notification;
            });
            return $notification;
        });
        $notifications->method('notify')->willReturnCallback(function () use (&$addressee): void {
            $this->notified[] = $addressee;
        });

        $users = $this->createMock(IUserManager::class);
        $users->method('callForAllUsers')->willReturnCallback(function (\Closure $callback): void {
            foreach (['ana', 'bea', 'service'] as $uid) {
                $user = $this->createMock(IUser::class);
                $user->method('getUID')->willReturn($uid);
                $callback($user);
            }
        });

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canRead')->willReturnCallback(fn(string $path, ?string $uid = null): bool => $uid !== 'service');

        $marks = [];
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('getValueString')->willReturnCallback(function (string $app, string $key, string $default) use (&$marks): string {
            return $marks[$key] ?? $default;
        });
        $appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value) use (&$marks): bool {
            $marks[$key] = $value;
            return true;
        });

        $publication = $this->createMock(PublicationStateService::class);
        $publication->method('effectivePublishState')->willReturnCallback(fn(array $page): string => $this->state ?? $page['status'] ?? 'published');

        $this->listener = new AvisoNotificationListener($notifications, $users, $permissions, $appConfig, $publication);
    }

    private function created(string $status, string $parent = self::PARENT): void {
        $this->listener->handle(new PageCreatedEvent($parent, 'Corte', 'page-1', 'ana', $status));
    }

    private function saved(string $status, string $by = 'ana'): void {
        $this->listener->handle(new PageSavedEvent(self::PARENT, 'Corte', 'page-1', $by, $status, 42));
    }

    public function testADraftNotifiesNobody(): void {
        $this->created('draft');
        $this->assertSame([], $this->notified);

        $this->saved('draft');
        $this->assertSame([], $this->notified);
    }

    public function testTheFirstPublishNotifiesEveryReaderButThePublisherOnce(): void {
        $this->created('draft');
        $this->saved('published');
        $this->saved('published');
        $this->saved('draft');
        $this->saved('published');

        $this->assertSame(['bea'], $this->notified);
    }

    public function testCreatedPublishedNotifiesAtCreation(): void {
        $this->created('published');
        $this->saved('published', 'bea');

        $this->assertSame(['bea'], $this->notified);
    }

    public function testAScheduledAvisoNotifiesOnTheFirstSaveAfterItsDate(): void {
        $this->state = 'scheduled';
        $this->created('published');
        $this->assertSame([], $this->notified);

        $this->state = null;
        $this->saved('published');
        $this->assertSame(['bea'], $this->notified);
    }

    public function testATeamAvisoNeverNotifies(): void {
        $this->created('published', 'es/Avisos/Sector Norte');

        $this->assertSame([], $this->notified);
    }
}
