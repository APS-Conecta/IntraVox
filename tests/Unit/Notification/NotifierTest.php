<?php

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Notification;

use OCA\IntraVox\Notification\Notifier;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

class NotifierTest extends TestCase {
    private function notifier(): Notifier {
        $urls = $this->createMock(IURLGenerator::class);
        $urls->method('linkToRouteAbsolute')->willReturnCallback(
            fn(string $route, array $args): string => 'https://cloud.test/' . $route . '/' . implode('/', $args)
        );
        return new Notifier($urls);
    }

    private function notification(string $app, string $subject): INotification {
        $n = $this->createMock(INotification::class);
        $n->method('getApp')->willReturn($app);
        $n->method('getSubject')->willReturn($subject);
        $n->method('getSubjectParameters')->willReturn(['title' => 'Cierre por feriado']);
        $n->method('getObjectId')->willReturn('page-aviso');
        return $n;
    }

    public function testTheAppIsNamedInicio(): void {
        $this->assertSame('Inicio', $this->notifier()->getName());
    }

    public function testAvisoGetsASpanishSubjectWithItsTitleAndLink(): void {
        $n = $this->notification('intravox', 'aviso');
        $n->expects($this->once())->method('setParsedSubject')
            ->with('Nuevo aviso del establecimiento: Cierre por feriado')->willReturnSelf();
        $n->expects($this->once())->method('setLink')
            ->with('https://cloud.test/intravox.page.showByUniqueId/page-aviso')->willReturnSelf();

        $this->assertSame($n, $this->notifier()->prepare($n, 'es'));
    }

    public function testAWaitingInicioIsAnnouncedInSpanishLinkingToTheAdminSetting(): void {
        $n = $this->notification('intravox', 'inicio');
        $n->expects($this->once())->method('setParsedSubject')
            ->with('Hay un nuevo Inicio disponible')->willReturnSelf();
        $n->expects($this->once())->method('setLink')
            ->with('https://cloud.test/settings.AdminSettings.index/intravox')->willReturnSelf();

        $this->assertSame($n, $this->notifier()->prepare($n, 'es'));
    }

    /** @dataProvider foreignProvider */
    public function testAnotherAppOrSubjectIsUnknown(string $app, string $subject): void {
        $this->expectException(UnknownNotificationException::class);
        $this->notifier()->prepare($this->notification($app, $subject), 'es');
    }

    public static function foreignProvider(): array {
        return [
            'another app' => ['files', 'aviso'],
            'another subject' => ['intravox', 'comment'],
        ];
    }
}
