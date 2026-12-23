<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Controller;

use OCA\IntraVox\Controller\SettingsApiController;
use OCA\IntraVox\Service\EngagementSettingsService;
use OCA\IntraVox\Service\PublicationSettingsService;
use OCA\IntraVox\Service\Site\InicioPage;
use OCA\IntraVox\Service\TelemetryService;
use OCA\IntraVox\Service\VideoDomainPolicy;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** POST /api/settings/inicio: administrators only; its answer says what happened to «Inicio». */
class AdoptInicioTest extends TestCase {

    /** @dataProvider outcomeProvider */
    public function testTheAnswerFollowsTheOutcome(bool $admin, bool|\Exception $adopted, int $status): void {
        $inicio = $this->createMock(InicioPage::class);
        $inicio->expects($admin ? $this->once() : $this->never())->method('adopt')
            ->willReturnCallback(fn (): bool => $adopted instanceof \Exception ? throw $adopted : $adopted);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('someone');
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isAdmin')->willReturn($admin);

        $controller = new SettingsApiController(
            'intravox',
            $this->createMock(IRequest::class),
            $this->createMock(EngagementSettingsService::class),
            $this->createMock(PublicationSettingsService::class),
            $this->createMock(TelemetryService::class),
            (new \ReflectionClass(VideoDomainPolicy::class))->newInstanceWithoutConstructor(), // final, and unused here
            $this->createMock(IConfig::class),
            $groups,
            $session,
            $this->createMock(LoggerInterface::class),
            $this->createMock(IL10N::class),
            $inicio,
        );

        $this->assertSame($status, $controller->adoptInicio()->getStatus());
    }

    /** @return array<string,array{bool,bool|\Exception,int}> */
    public static function outcomeProvider(): array {
        return [
            'adopted' => [true, true, 200],
            'not an administrator' => [false, true, 403],
            'nothing waits' => [true, false, 409],
            'the old page cannot be kept' => [true, new \RuntimeException('no version'), 500],
        ];
    }
}
