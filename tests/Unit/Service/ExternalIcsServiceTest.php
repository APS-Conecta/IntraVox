<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Service\ExternalIcsService;
use OCA\IntraVox\Service\Sanitize\OutboundUrlValidator;
use OCA\IntraVox\Service\Sanitize\OwnOrigin;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsOwnOriginConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The ICS URL policy at the service seam (IntraVox#52): ExternalIcsService
 * validates before it fetches. The instance's own published calendar link —
 * OwnOrigin, http and local address included — is the one URL allowed past
 * validateUrl, and the one fetch allowed to hit a local address
 * (allow_local_address, the IClientService layer OutboundUrlValidator's
 * docblock names). Every other local or private address, and every other http
 * URL, is refused before any fetch happens.
 */
class ExternalIcsServiceTest extends TestCase {
	use BuildsOwnOriginConfig;

	private const OWN_ORIGIN = 'http://localhost';

	private \DateTimeImmutable $rangeStart;
	private \DateTimeImmutable $rangeEnd;

	protected function setUp(): void {
		parent::setUp();
		$this->rangeStart = new \DateTimeImmutable('now - 1 day');
		$this->rangeEnd = new \DateTimeImmutable('now + 30 days');
	}

	/** The ICS body of a published calendar holding one event three days out. */
	private function ics(): string {
		$start = (new \DateTimeImmutable('now + 3 days'))->setTime(10, 0, 0);
		$stamp = fn (\DateTimeImmutable $d): string => $d->format('Ymd\THis\Z');
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//IntraVox tests//EN\r\n" .
			"BEGIN:VEVENT\r\nUID:own-origin-event-1@tests\r\nDTSTAMP:{$stamp(new \DateTimeImmutable('now'))}\r\n" .
			"DTSTART:{$stamp($start)}\r\nDTEND:{$stamp($start->modify('+1 hour'))}\r\n" .
			"SUMMARY:Jornada de vacunación de muestra\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
	}

	/** The service as the container wires it: a client asserting $expectedLocal (allow_local_address) and answering $ics, the real validator, the own origin. */
	private function service(string $ics, bool $expectedLocal, ?string $configuredOrigin = self::OWN_ORIGIN): ExternalIcsService {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($ics);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $uri, array $options) use ($response, $expectedLocal) {
				$this->assertSame(
					$expectedLocal,
					$options['nextcloud']['allow_local_address'] ?? false,
					'allow_local_address must follow the own origin: ' . $uri
				);
				return $response;
			}
		);

		return new ExternalIcsService(
			$this->clientServiceAnswering($client),
			$this->neverCachingFactory(),
			$this->createMock(LoggerInterface::class),
			new OutboundUrlValidator(),
			new OwnOrigin($this->configWith($configuredOrigin)),
		);
	}

	private function clientServiceAnswering(IClient $client): IClientService {
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		return $clientService;
	}

	/**
	 * The seam the ticket names: the instance's own published link, http and
	 * local, is fetched and its event comes back in CalendarService's format.
	 */
	public function testTheInstancesOwnPublishedLinkIsFetchedHttpAndLocalIncluded(): void {
		$service = $this->service($this->ics(), true);
		$events = $service->getEvents(
			'http://localhost/remote.php/dav/public-calendars/token/?export',
			$this->rangeStart,
			$this->rangeEnd,
		);

		$this->assertSame('Jornada de vacunación de muestra', $events[0]['summary']);
		$this->assertTrue($events[0]['isExternal']);
	}

	/** A public https URL still fetches with allow_local_address off: the allowance is the own origin alone. */
	public function testAPublicHttpsUrlFetchesWithLocalAddressesStillRefused(): void {
		$service = $this->service($this->ics(), false);
		$events = $service->getEvents('https://93.184.216.34/cal.ics', $this->rangeStart, $this->rangeEnd);
		$this->assertSame('Jornada de vacunación de muestra', $events[0]['summary']);
	}

	/**
	 * The other side of the ruling: with the own origin configured, every other
	 * local or private address — and every other http URL — is refused before
	 * the fetch, exactly as on main.
	 */
	public function testEveryOtherLocalOrHttpUrlIsRefusedBeforeTheFetch(): void {
		$client = $this->createMock(IClient::class);
		$client->expects($this->never())->method('get');

		$refused = new ExternalIcsService(
			$this->clientServiceAnswering($client),
			$this->neverCachingFactory(),
			$this->createMock(LoggerInterface::class),
			new OutboundUrlValidator(),
			new OwnOrigin($this->configWith(self::OWN_ORIGIN)),
		);

		foreach ([
			'http://127.0.0.1/cal.ics' => 'a different local address',
			'http://localhost:8080/cal.ics' => 'the own host on another port',
			'https://[::1]/cal.ics' => 'an IPv6 loopback',
			'http://calendario.example.org/insecure.ics' => 'http outside the own origin',
		] as $url => $reason) {
			try {
				$refused->getEvents($url, $this->rangeStart, $this->rangeEnd);
				$this->fail("$url ($reason) was not refused");
			} catch (\InvalidArgumentException $e) {
				// Refused before the fetch, as on main.
			}
		}
	}

	/** Without the own origin configured, the own-origin URL is refused too (the pre-#52 behaviour). */
	public function testAnUnsetOwnOriginRefusesTheOwnHostToo(): void {
		$service = $this->service($this->ics(), false, null);
		$this->expectException(\InvalidArgumentException::class);
		$service->getEvents('http://localhost/cal.ics', $this->rangeStart, $this->rangeEnd);
	}

	private function neverCachingFactory(): ICacheFactory {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(false);
		return $cacheFactory;
	}

	private function configWith(?string $configuredOrigin): IConfig {
		return $this->ownOriginConfig($configuredOrigin);
	}
}
