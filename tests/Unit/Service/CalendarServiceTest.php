<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Service\CalendarService;
use OCA\IntraVox\Service\ExternalIcsService;
use OCA\IntraVox\Service\Sanitize\OwnOrigin;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsOwnOriginConfig;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsServiceDoubles;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IDateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime;

/**
 * The order of a calendar block's events, over the suite's own health days: rows of
 * aps/provisionador/efemerides.csv of APS-Conecta/gestion-aio at 1c7f5646, written to the feed
 * as its calendar step writes them (yearly, all day), and read as «Inicio»'s block reads them:
 * from the moment the person looks to 30 days later.
 */
class CalendarServiceTest extends TestCase {
	use BuildsOwnOriginConfig;
	use BuildsServiceDoubles;

	/** The link the site command was given as `efemerides`. */
	private const HEALTH_DAYS = 'http://localhost/remote.php/dav/public-calendars/token?export';

	private const BREAST = 'Mes de Concientización sobre el Cáncer de Mama (Octubre Rosa)';
	private const ORAL = 'Mes de la Salud Bucal';
	private const MENTAL = 'Mes de la Salud Mental';
	private const POLIO = 'Día Mundial de la Polio';
	private const LEAD = 'Semana Internacional de Prevención de la Intoxicación por Plomo';
	private const THERAPY = 'Día Mundial de la Terapia Ocupacional';
	private const CARE = 'Día Internacional de los Cuidados y el Apoyo';
	private const PSORIASIS = 'Día Mundial de la Psoriasis';
	private const STROKE = 'Día Mundial del Accidente Cerebrovascular (ACV)';
	private const STROKE_CHILE = 'Día Nacional de la Prevención del Accidente Cerebrovascular';
	private const HEPATITIS = 'Día Mundial contra la Hepatitis';

	/** Name, yearly rule, first day and the day after the last one. */
	private const ROWS = [
		[self::HEPATITIS, 'FREQ=YEARLY;BYMONTH=7;BYMONTHDAY=28', '20270728', '20270729'],
		[self::BREAST, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=1', '20271001', '20271101'],
		[self::ORAL, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=1', '20271001', '20271101'],
		[self::MENTAL, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=1', '20271001', '20271101'],
		[self::POLIO, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=24', '20271024', '20271025'],
		[self::LEAD, 'FREQ=YEARLY;BYMONTH=10;BYDAY=SU;BYMONTHDAY=18,19,20,21,22,23,24', '20271024', '20271031'],
		[self::THERAPY, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=27', '20271027', '20271028'],
		[self::CARE, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=29', '20271029', '20271030'],
		[self::PSORIASIS, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=29', '20271029', '20271030'],
		[self::STROKE, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=29', '20271029', '20271030'],
		[self::STROKE_CHILE, 'FREQ=YEARLY;BYMONTH=10;BYMONTHDAY=29', '20271029', '20271030'],
	];

	/** The health days of the 30 days from 25 October: those to come, then those under way. */
	private const FROM_25 = [
		self::THERAPY, self::CARE, self::PSORIASIS, self::STROKE, self::STROKE_CHILE,
		self::BREAST, self::ORAL, self::MENTAL, self::LEAD,
	];

	/** What a block shows of the feed at $links at the moment $now, for a person in Chile. */
	private function shown(string $now, int $limit = 4, array $links = [self::HEALTH_DAYS], array $calendars = [], ?VCalendar $feed = null): array {
		$response = $this->createConfiguredMock(IResponse::class, ['getBody' => ($feed ?? $this->feed())->serialize()]);
		$client = $this->createConfiguredMock(IClient::class, ['get' => $response]);
		$config = $this->ownOriginConfig('http://localhost');
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, $default = '') => $key === 'site_efemerides' ? self::HEALTH_DAYS : $default
		);
		$service = $this->buildOver(
			CalendarService::class,
			$this->buildOver(ExternalIcsService::class, $this->createConfiguredMock(IClientService::class, ['newClient' => $client]), new OwnOrigin($config)),
			$config,
			$this->createConfiguredMock(IDateTimeZone::class, ['getTimeZone' => new \DateTimeZone('America/Santiago')]),
		);
		// The browser sends the moment in UTC.
		$start = (new \DateTimeImmutable($now, new \DateTimeZone('America/Santiago')))->setTimezone(new \DateTimeZone('UTC'));
		return array_column($service->getEvents('ana', $calendars, $start, $start->modify('+30 days'), $limit, $links), 'summary');
	}

	private function feed(): VCalendar {
		$feed = new VCalendar();
		foreach (self::ROWS as $i => [$name, $rule, $start, $end]) {
			$event = $feed->add('VEVENT', ['UID' => "dia-{$i}", 'SUMMARY' => $name, 'RRULE' => $rule]);
			$event->add('DTSTART', $start, ['VALUE' => 'DATE']);
			$event->add('DTEND', $end, ['VALUE' => 'DATE']);
		}
		return $feed;
	}

	/** The feed with a talk at an hour of Chile. */
	private function feedWithTalk(string $start, ?string $end): VCalendar {
		$feed = $this->feed();
		$chile = new \DateTimeZone('America/Santiago');
		$talk = $feed->add('VEVENT', ['UID' => 'charla', 'SUMMARY' => 'Charla de muestra', 'DTSTART' => new \DateTimeImmutable($start, $chile)]);
		if ($end !== null) {
			$talk->add('DTEND', new \DateTimeImmutable($end, $chile));
		}
		return $feed;
	}

	#[DataProvider('days')]
	public function testTheHealthDaysOfTodayAndLaterComeBeforeWhatIsUnderWay(string $now, array $expected): void {
		$this->assertSame($expected, $this->shown($now));
	}

	public static function days(): array {
		$from24 = [self::POLIO, self::LEAD, self::THERAPY, self::CARE];
		return [
			'24 October, in the morning' => ['2027-10-24 09:00', $from24],
			'24 October, at its last minute' => ['2027-10-24 23:59', $from24],
			'25 October, at its first minute' => ['2027-10-25 00:00', [self::THERAPY, self::CARE, self::PSORIASIS, self::STROKE]],
			'27 October, in the evening (UTC-3)' => ['2027-10-27 22:00', [self::THERAPY, self::CARE, self::PSORIASIS, self::STROKE]],
			'29 October, in the evening' => ['2027-10-29 22:00', [self::CARE, self::PSORIASIS, self::STROKE, self::STROKE_CHILE]],
			'30 October, with no day to come' => ['2027-10-30 09:00', [self::BREAST, self::ORAL, self::MENTAL, self::LEAD]],
			'28 July, in the evening (UTC-4)' => ['2027-07-28 22:00', [self::HEPATITIS]],
			'29 July, with nothing under way' => ['2027-07-29 09:00', []],
		];
	}

	public function testWhatIsUnderWayTakesThePlacesLeft(): void {
		$this->assertSame(
			[self::THERAPY, self::CARE, self::PSORIASIS, self::STROKE, self::STROKE_CHILE, self::BREAST, self::ORAL],
			$this->shown('2027-10-25 09:00', 7),
		);
	}

	/** An event with an hour, as a jefatura can add one, belongs to its day in Chile: 24 October at 22:00 is the 25th in UTC. */
	public function testAnEventWithAnHourCountsOnThePersonsDay(): void {
		$feed = $this->feedWithTalk('2027-10-24 22:00', '2027-10-25 10:00');

		$this->assertSame([self::POLIO, self::LEAD, 'Charla de muestra', self::THERAPY], $this->shown('2027-10-24 23:00', feed: $feed));
		$this->assertSame(
			[self::THERAPY, self::CARE, self::PSORIASIS, self::STROKE, self::STROKE_CHILE],
			$this->shown('2027-10-25 09:00', 5, feed: $feed),
		);
		$this->assertSame([...self::FROM_25, 'Charla de muestra'], $this->shown('2027-10-25 09:00', 10, feed: $feed));
	}

	/** What ended by the person's midnight is neither coming nor under way. */
	#[DataProvider('endedTalks')]
	public function testAnEventWithAnHourThatEndedBeforeTodayIsLeftOut(string $start, ?string $end): void {
		$this->assertSame(self::FROM_25, $this->shown('2027-10-25 09:00', 10, feed: $this->feedWithTalk($start, $end)));
	}

	public static function endedTalks(): array {
		return [
			'ended in the evening' => ['2027-10-24 20:00', '2027-10-24 21:30'],
			'ended at midnight' => ['2027-10-24 22:00', '2027-10-25 00:00'],
			'without an end' => ['2027-10-24 21:30', null],
		];
	}

	public function testAnAllDayEventOfTodayWithoutAnEndStays(): void {
		$feed = $this->feed();
		$feed->add('VEVENT', ['UID' => 'dia', 'SUMMARY' => 'Día de muestra'])->add('DTSTART', '20271025', ['VALUE' => 'DATE']);

		$this->assertSame(['Día de muestra', self::THERAPY], $this->shown('2027-10-25 09:00', 2, feed: $feed));
	}

	/** An editor's own block: the same days, from another link or beside another calendar. */
	#[DataProvider('ownBlocks')]
	public function testAnEditorsOwnBlockOrdersByStart(array $links, array $calendars): void {
		$this->assertSame([self::BREAST, self::ORAL, self::MENTAL, self::POLIO], $this->shown('2027-10-24 09:00', 4, $links, $calendars));
	}

	public static function ownBlocks(): array {
		return [
			'another link' => [['http://localhost/remote.php/dav/public-calendars/own?export'], []],
			'the health days beside a calendar' => [[self::HEALTH_DAYS], ['personal']],
		];
	}

	/** A calendar of Nextcloud hands over each date with its parameters as sabre's objects, not as strings (CalDavBackend::transformSearchProperty()). */
	#[DataProvider('calendarStarts')]
	public function testACalendarOfNextcloudSaysWhichEventsAreAllDay(string $start, array $parameters, string $sent, bool $allDay): void {
		$date = (new VCalendar())->add('VEVENT')->add('DTSTART', $start, $parameters);
		$calendar = $this->createConfiguredMock(ICalendar::class, [
			'getKey' => 'personal',
			'search' => [['objects' => [['SUMMARY' => ['Muestra', []], 'DTSTART' => [$date->getDateTime(), $date->parameters()]]]]],
		]);
		$service = $this->buildOver(CalendarService::class, $this->createConfiguredMock(IManager::class, ['getCalendarsForPrincipal' => [$calendar]]));

		$events = $service->getEvents('ana', ['personal'], new \DateTimeImmutable('2027-10-01'), new \DateTimeImmutable('2027-10-31'));

		$this->assertSame([[$sent, $allDay]], array_map(static fn (array $event): array => [$event['start'], $event['isAllDay']], $events));
	}

	public static function calendarStarts(): array {
		return [
			'all day' => ['20271027', ['VALUE' => 'DATE'], '2027-10-27T00:00:00+00:00', true],
			'at an hour of UTC' => ['20271027T130000Z', [], '2027-10-27T13:00:00+00:00', false],
			'at an hour of Chile' => ['20271027T100000', ['TZID' => 'America/Santiago'], '2027-10-27T10:00:00-03:00', false],
			'at an hour, saying so' => ['20271027T130000Z', ['VALUE' => 'DATE-TIME'], '2027-10-27T13:00:00+00:00', false],
		];
	}

	/** An all-day event is measured, and placed, by the hour the range was written with, and an event with an hour by its moment. */
	#[DataProvider('ranges')]
	public function testAnAllDayEventFollowsTheHourTheRangeWasWrittenWith(string $start, string $end, array $expected): void {
		$range = [new \DateTimeImmutable($start), new \DateTimeImmutable($end)];
		// As CalendarImpl::search() answers: what each date of the expanded calendar reads as, with its parameters.
		$search = fn (string $pattern, array $properties, array $options): array => [['objects' => array_map(
			static fn (VEvent $event): array => array_map(
				static fn (Property $property): array => [$property instanceof DateTime ? $property->getDateTime() : $property->getValue(), $property->parameters()],
				array_filter(array_map(static fn (string $name) => $event->$name, array_combine(self::READ, self::READ))),
			),
			$this->agenda()->expand($options['timerange']['start'], $options['timerange']['end'])->select('VEVENT'),
		)]];
		$calendar = $this->createConfiguredMock(ICalendar::class, ['getKey' => 'personal']);
		$calendar->method('search')->willReturnCallback($search);
		$response = $this->createConfiguredMock(IResponse::class, ['getBody' => $this->agenda()->serialize()]);
		$client = $this->createConfiguredMock(IClient::class, ['get' => $response]);
		$service = $this->buildOver(
			CalendarService::class,
			$this->createConfiguredMock(IManager::class, ['getCalendarsForPrincipal' => [$calendar]]),
			$this->buildOver(ExternalIcsService::class, $this->createConfiguredMock(IClientService::class, ['newClient' => $client]), new OwnOrigin($this->ownOriginConfig('http://localhost'))),
		);

		$this->assertSame($expected, array_column($service->getEvents('ana', ['personal'], ...$range, limit: 20), 'summary'), 'a calendar of Nextcloud');
		$this->assertSame($expected, array_column($service->getEvents('ana', [], ...$range, limit: 20, externalIcsUrls: ['http://localhost/agenda.ics']), 'summary'), 'a public link');
	}

	public static function ranges(): array {
		$today = ['Día 17', 'Cumpleaños del 17'];
		$later = ['Día 21', 'Día 22', 'Turno de las 00:00'];
		return [
			'from the evening in Chile' => ['2027-11-17T22:00:00-03:00', '2027-12-18T01:00:00Z', [...$today, 'Charla en curso', 'Día 18', ...$later]],
			'from the last minute of the day' => ['2027-11-17T23:59:00-03:00', '2027-12-18T02:59:00Z', [...$today, 'Día 18', ...$later]],
			'from midnight' => ['2027-11-18T00:00:00-03:00', '2027-12-18T03:00:00Z', ['Día 18', ...$later]],
			'from the morning east of UTC' => ['2027-11-17T08:00:00+13:00', '2027-12-16T19:00:00Z', [...$today, 'Día 18', 'Charla terminada', 'Charla en curso', ...$later]],
			'a week in Chile' => ['2027-11-15T00:00:00-03:00', '2027-11-22T00:00:00-03:00', ['Día 16', ...$today, 'Charla terminada', 'Charla en curso', 'Día 18', 'Día 21']],
			'written in UTC, as a past range is' => ['2027-11-18T01:00:00Z', '2027-11-22T01:00:00Z', ['Día 18', 'Charla en curso', 'Día 21', 'Día 22']],
		];
	}

	/** The properties CalendarService reads of an event. */
	private const READ = ['UID', 'SUMMARY', 'DTSTART', 'DTEND', 'DURATION'];

	/** Days of November 2027, a yearly one with no end, two talks in the evening of the 17th in Chile, the second with a duration for an end, and a shift at 00:00 of the 22nd there, saved first. */
	private function agenda(): VCalendar {
		$agenda = new VCalendar();
		$agenda->add('VEVENT', ['UID' => 'medianoche', 'SUMMARY' => 'Turno de las 00:00', 'DTSTART' => '20271122T030000Z', 'DTEND' => '20271122T040000Z']);
		foreach ([16, 17, 18, 21, 22] as $day) {
			$event = $agenda->add('VEVENT', ['UID' => "dia-{$day}", 'SUMMARY' => "Día {$day}"]);
			$event->add('DTSTART', "202711{$day}", ['VALUE' => 'DATE']);
			$event->add('DTEND', '202711' . ($day + 1), ['VALUE' => 'DATE']);
		}
		$agenda->add('VEVENT', ['UID' => 'cumple', 'SUMMARY' => 'Cumpleaños del 17', 'RRULE' => 'FREQ=YEARLY'])->add('DTSTART', '20201117', ['VALUE' => 'DATE']);
		$agenda->add('VEVENT', ['UID' => 'antes', 'SUMMARY' => 'Charla terminada', 'DTSTART' => '20271117T230000Z', 'DTEND' => '20271118T003000Z']);
		$agenda->add('VEVENT', ['UID' => 'ahora', 'SUMMARY' => 'Charla en curso', 'DTSTART' => '20271118T003000Z', 'DURATION' => 'PT1H']);
		return $agenda;
	}
}
