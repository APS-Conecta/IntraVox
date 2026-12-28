<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Calendar;
use OCA\IntraVox\Service\HealthDaysService;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The health days in a person's Calendario: which calendar is shared, with whom, and when it is left as it is. */
class HealthDaysServiceTest extends TestCase {
	private const OWN = ['id' => 7];
	private const HEALTH_DAYS = ['id' => 42];

	private CalDavBackend&MockObject $calDav;

	protected function setUp(): void {
		parent::setUp();
		$this->calDav = $this->createMock(CalDavBackend::class);
		$this->calDav->method('getPublicCalendar')->with('AbC123')->willReturn(self::HEALTH_DAYS);
	}

	private function add(string $link = 'https://suite.example/remote.php/dav/public-calendars/AbC123?export'): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->with('intravox', 'site_efemerides')->willReturn($link);
		(new HealthDaysService($this->calDav, $config, $this->createMock(IL10N::class), $this->createMock(LoggerInterface::class)))->addFor('ana');
	}

	/** What the person has in Calendario, each time the service asks. */
	private function calendars(array ...$answers): void {
		$this->calDav->method('getCalendarsForUser')->with('principals/users/ana')->willReturnOnConsecutiveCalls(...$answers);
	}

	#[DataProvider('links')]
	public function testTheCalendarOfTheKeptLinkIsSharedReadOnlyWithThePersonAlone(string $link): void {
		$this->calendars([self::OWN], [self::OWN, self::HEALTH_DAYS]);
		$this->calDav->expects($this->once())->method('updateShares')->with(
			$this->callback(static fn (Calendar $calendar): bool => $calendar->getResourceId() === 42),
			[['href' => 'principal:principals/users/ana', 'readOnly' => true]],
			[],
		);
		$this->add($link);
	}

	public static function links(): array {
		return [
			'as the suite writes it' => ['https://suite.example/remote.php/dav/public-calendars/AbC123?export'],
			'with a slash before the query' => ['https://suite.example/remote.php/dav/public-calendars/AbC123/?export'],
			'below a path of its own' => ['https://suite.example/nube/remote.php/dav/public-calendars/AbC123?export'],
		];
	}

	/** Sharing it read only with somebody who edits it would take the write access away. */
	public function testACalendarThePersonHasIsLeftAsItIs(): void {
		$this->calendars([self::OWN, self::HEALTH_DAYS]);
		$this->calDav->expects($this->never())->method('updateShares');
		$this->add();
	}

	/** Nextcloud leaves out an account it does not accept, without an error. */
	public function testAShareNextcloudLeftOutIsAnError(): void {
		$this->calendars([self::OWN], [self::OWN]);
		$this->expectException(\RuntimeException::class);
		$this->add();
	}
}
