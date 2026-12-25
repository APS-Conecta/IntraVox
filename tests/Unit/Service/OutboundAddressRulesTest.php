<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OCA\IntraVox\Service\ExternalIcsService;
use OCA\IntraVox\Service\Feed\FeedArticleStore;
use OCA\IntraVox\Service\Feed\FeedImageProxy;
use OCA\IntraVox\Service\Feed\FeedResponseReader;
use OCA\IntraVox\Service\FeedReaderService;
use OCA\IntraVox\Service\Folder\FolderContext;
use OCA\IntraVox\Service\LmsOAuthService;
use OCA\IntraVox\Service\LmsTokenService;
use OCA\IntraVox\Service\Sanitize\MediaSanitizer;
use OCA\IntraVox\Service\Sanitize\OutboundRequest;
use OCA\IntraVox\Service\Sanitize\OutboundUrlValidator;
use OCA\IntraVox\Service\Sanitize\OwnOrigin;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsIcs;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsOwnOriginConfig;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsServiceDoubles;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICacheFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The address rules hold for every address a feed requests. The stand-in
 * client is a real Guzzle client over canned answers, so redirects are followed
 * as Guzzle follows them; Nextcloud's own client options are not applied.
 */
class OutboundAddressRulesTest extends TestCase {
	use BuildsIcs;
	use BuildsOwnOriginConfig;
	use BuildsServiceDoubles;

	private const FEED = 'https://93.184.216.34/feed';
	/** An address the rules refuse: its host does not resolve. */
	private const REFUSED = 'https://feed.invalid/next';
	private const RSS = '<rss version="2.0"><channel><title>Noticias</title><item><title>Aviso</title></item></channel></rss>';

	private MockHandler $answers;

	/** A client service whose requests Guzzle answers from $answers, in order. */
	private function clients(Response ...$answers): IClientService {
		$this->answers = new MockHandler($answers);
		$guzzle = new Guzzle(['handler' => HandlerStack::create($this->answers)]);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $uri, array $options) use ($guzzle): IResponse {
			$answer = $guzzle->get($uri, $options);
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($answer->getStatusCode());
			$response->method('getHeader')->willReturnCallback($answer->getHeaderLine(...));
			$response->method('getBody')->willReturn((string)$answer->getBody());
			return $response;
		});
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		return $service;
	}

	private function redirect(string $to): Response {
		return new Response(302, ['Location' => $to]);
	}

	private function feeds(IClientService $clients): FeedReaderService {
		$proxy = $this->createMock(FeedImageProxy::class);
		$proxy->method('attachMoodleToken')->willReturnArgument(0);
		$articles = $this->createMock(FeedArticleStore::class);
		$articles->method('putAll')->willReturnArgument(1);

		return new FeedReaderService(
			$clients,
			$this->createMock(ICacheFactory::class),
			$this->ownOriginConfig(null),
			$this->createMock(ICrypto::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(LmsTokenService::class),
			$this->createMock(LmsOAuthService::class),
			new OutboundUrlValidator(),
			new MediaSanitizer($this->createMock(LoggerInterface::class), $this->createMock(\OCP\IL10N::class)),
			new FeedResponseReader(),
			$proxy,
			$articles,
			$this->doubleOrBuild(FolderContext::class),
		);
	}

	private function fetchRss(Response ...$answers): array {
		return $this->feeds($this->clients(...$answers))->fetchFeed('rss', ['url' => self::FEED]);
	}

	private function events(Response ...$answers): array {
		$calendar = new ExternalIcsService(
			$this->clients(...$answers),
			$this->createMock(ICacheFactory::class),
			$this->createMock(LoggerInterface::class),
			new OutboundUrlValidator(),
			new OwnOrigin($this->ownOriginConfig('http://localhost')),
		);
		return $calendar->getEvents(self::FEED, new \DateTimeImmutable('now - 1 day'), new \DateTimeImmutable('now + 30 days'));
	}

	private function calendar(): Response {
		return new Response(200, [], $this->ics());
	}

	public function testARedirectedFeedStillLoads(): void {
		$result = $this->fetchRss($this->redirect('/moved'), new Response(200, [], self::RSS));
		$this->assertSame('Aviso', $result['items'][0]['title']);
	}

	public function testEveryAddressOfAFeedPassesTheRules(): void {
		$result = $this->fetchRss($this->redirect(self::REFUSED), new Response(200, [], self::RSS));
		$this->assertSame([], $result['items']);
		$this->assertCount(1, $this->answers, 'the refused address is not requested');
	}

	public function testFiveRedirectsAreFollowedAndSixAreNot(): void {
		$hops = fn (int $n): array => [...array_fill(0, $n, $this->redirect(self::FEED)), new Response(200, [], self::RSS)];
		$this->assertCount(1, $this->fetchRss(...$hops(OutboundRequest::MAX_REDIRECTS))['items']);
		$this->assertSame([], $this->fetchRss(...$hops(OutboundRequest::MAX_REDIRECTS + 1))['items']);
		$this->assertSame(5, OutboundRequest::MAX_REDIRECTS);
	}

	public function testEveryAddressOfAProxiedImagePassesTheRules(): void {
		$feeds = $this->feeds($this->clients($this->redirect(self::REFUSED), new Response(200, ['Content-Type' => 'image/png'], 'png')));
		$this->expectException(\InvalidArgumentException::class);
		$feeds->proxyImage(self::FEED);
	}

	public function testARedirectedImageStillLoads(): void {
		$feeds = $this->feeds($this->clients($this->redirect('/moved.png'), new Response(200, ['Content-Type' => 'image/png'], 'png')));
		$this->assertSame('png', $feeds->proxyImage(self::FEED)['body']);
	}

	public function testARedirectedCalendarStillLoads(): void {
		$this->assertSame('Jornada de vacunación de muestra', $this->events($this->redirect('/moved'), $this->calendar())[0]['summary']);
	}

	public function testEveryAddressOfACalendarPassesTheRules(): void {
		$this->assertSame([], $this->events($this->redirect(self::REFUSED), $this->calendar()));
		$this->assertCount(1, $this->answers);
	}

	public function testTheCalendarSchemeRuleHoldsForEveryAddress(): void {
		$this->assertSame([], $this->events($this->redirect('http://93.184.216.34/feed'), $this->calendar()));
		$this->assertCount(1, $this->answers);
	}

	public function testTheInstancesOwnOriginStaysAllowedAsATarget(): void {
		$this->assertCount(1, $this->events($this->redirect('http://localhost/export'), $this->calendar()));
	}
}
