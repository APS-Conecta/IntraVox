<?php
declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Tests\Unit\Service\AppBlock;

use OCA\IntraVox\Service\AppBlock\AppBlockService;
use OCA\IntraVox\Service\ExternalIcsService;
use OCA\IntraVox\Service\Sanitize\OwnOrigin;
use OCA\IntraVox\Service\Sanitize\UrlSanitizer;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsOwnOriginConfig;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsServiceDoubles;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;

/** A widget with both item APIs, which the browser seam cannot tell apart by what it shows. */
interface BothItemApis extends IAPIWidget, IAPIWidgetV2 {
}

/** A widget with items and buttons, as «Mis días» of Recursos Humanos is. */
interface ItemsAndButtons extends IAPIWidgetV2, IButtonWidget {
}

/**
 * Which dashboard widgets an app block reads (spec IntraVox#34 «App block»).
 *
 * Core's widget manager is the only collaborator, so these tests pin the
 * selection the service makes among its widgets: a registered widget with an item
 * API serves its items, empty text, title, URL and buttons for the viewer — the V2 API when
 * it has both — and anything else, an id registered nowhere or a widget with
 * neither item API, answers null, which is the block hiding.
 *
 * Calendario's block also reads the health days at the link the site command kept, to leave
 * them out (IntraVox#228): there the HTTP client stands in for that link.
 */
class AppBlockServiceTest extends TestCase {
	use BuildsOwnOriginConfig;
	use BuildsServiceDoubles;

	/** The link the site command was given as `efemerides`. */
	private const HEALTH_DAYS = 'http://localhost/remote.php/dav/public-calendars/token?export';

	private const NO_EVENTS = 'No hay eventos próximos';

	private IManager $manager;
	private IClient&\PHPUnit\Framework\MockObject\MockObject $client;
	private LoggerInterface $logger;
	private AppBlockService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(IManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->client = $this->createMock(IClient::class);
		$this->service = $this->serviceWithLink(self::HEALTH_DAYS);
	}

	/** The service of an instance whose site command was given $link as `efemerides`. */
	private function serviceWithLink(string $link): AppBlockService {
		$config = $this->ownOriginConfig('http://localhost');
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, $default = '') => $key === 'site_efemerides' ? $link : $default
		);
		$clients = $this->createConfiguredMock(IClientService::class, ['newClient' => $this->client]);
		$feeds = $this->buildOver(ExternalIcsService::class, $clients, new OwnOrigin($config));
		return new AppBlockService($this->manager, new UrlSanitizer(), $this->logger, $config, $feeds);
	}

	public function testARegisteredV2WidgetServesItsItems(): void {
		$widget = $this->createMock(IAPIWidgetV2::class);
		$widget->method('getId')->willReturn('files-favorites');
		$widget->expects($this->once())
			->method('getItemsV2')
			->with('sample-staff', null, 3)
			->willReturn(new WidgetItems([
				new WidgetItem('acta-a.txt', '', 'http://localhost/index.php/f/196', 'http://localhost/index.php/core/preview?fileId=196'),
			]));
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$block = $this->service->getBlock('sample-staff', 'files-favorites', 3);

		$this->assertSame([
			[
				'subtitle' => '',
				'title' => 'acta-a.txt',
				'link' => 'http://localhost/index.php/f/196',
				'iconUrl' => 'http://localhost/index.php/core/preview?fileId=196',
				'overlayIconUrl' => '',
				'sinceId' => '',
			],
		], $block['items']);
	}

	/** The block carries what the widget says of itself: its empty text, title and URL. */
	public function testAWidgetWithNoItemsAnswersItsEmptyTextTitleAndUrl(): void {
		$widget = $this->createMock(IAPIWidgetV2::class);
		$widget->method('getId')->willReturn('files-favorites');
		$widget->method('getTitle')->willReturn('Archivos favoritos');
		$widget->method('getUrl')->willReturn('http://localhost/index.php/apps/files/favorites');
		$widget->method('getItemsV2')->willReturn(new WidgetItems([], 'No hay favoritos'));
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$this->assertSame([
			'items' => [],
			'emptyText' => 'No hay favoritos',
			'title' => 'Archivos favoritos',
			'url' => 'http://localhost/index.php/apps/files/favorites',
			'buttons' => [],
		], $this->service->getBlock('sample-newcomer', 'files-favorites', 3));
	}

	/** A widget with no URL of its own answers an empty one: the block draws no «Abrir …». */
	public function testAWidgetWithoutUrlAnswersAnEmptyUrl(): void {
		$widget = $this->createMock(IAPIWidgetV2::class);
		$widget->method('getId')->willReturn('files-favorites');
		$widget->method('getUrl')->willReturn(null);
		$widget->method('getItemsV2')->willReturn(new WidgetItems([]));
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$this->assertSame('', $this->service->getBlock('sample-staff', 'files-favorites', 3)['url']);
	}

	/** Another app's addresses: an unsafe one leaves the item its text, the block no «Abrir …», and an accent is encoded. */
	public function testAnUnsafeItemLinkOrUrlDoesNotReachThePage(): void {
		$items = [
			new WidgetItem('Con script', '', 'javascript:alert(1)'),
			new WidgetItem('Pedir días', '', '/index.php/apps/recursos_humanos/pedir-días'),
			new WidgetItem('Con espacio', '', '/a b'),
		];
		$v2 = $this->createMock(IAPIWidgetV2::class);
		$v2->method('getId')->willReturn('v2');
		$v2->method('getUrl')->willReturn('javascript:alert(1)');
		$v2->method('getItemsV2')->willReturn(new WidgetItems($items));
		$v1 = $this->createMock(IAPIWidget::class);
		$v1->method('getId')->willReturn('v1');
		$v1->method('getUrl')->willReturn('/index.php/apps/recursos_humanos/días');
		$v1->method('getItems')->willReturn($items);
		$this->manager->method('getWidgets')->willReturn([$v2, $v1]);

		foreach (['v2' => '', 'v1' => '/index.php/apps/recursos_humanos/d%C3%ADas'] as $id => $url) {
			$block = $this->service->getBlock('sample-staff', $id, 3);

			$this->assertSame(
				['Con script' => '', 'Pedir días' => '/index.php/apps/recursos_humanos/pedir-d%C3%ADas', 'Con espacio' => '/a%20b'],
				array_column($block['items'], 'link', 'title'),
			);
			$this->assertSame($url, $block['url']);
		}
	}

	/** The one registered widget, with one item; the test says what its buttons answer. */
	private function widgetWithButtons(): ItemsAndButtons&\PHPUnit\Framework\MockObject\MockObject {
		$widget = $this->createMock(ItemsAndButtons::class);
		$widget->method('getId')->willReturn('recursos_humanos-mis-dias');
		$widget->method('getItemsV2')->willReturn(new WidgetItems([new WidgetItem('Feriado legal')]));
		$this->manager->method('getWidgets')->willReturn([$widget]);
		return $widget;
	}

	/** Another app's data: a button is a text and a safe address, and no text names two links. */
	public function testAWidgetsButtonsAnswerTheirTextAndLinkForTheViewer(): void {
		$this->widgetWithButtons()->expects($this->once())
			->method('getWidgetButtons')
			->with('sample-staff')
			->willReturn([
				new WidgetButton(WidgetButton::TYPE_NEW, 'https://localhost/index.php/apps/recursos_humanos/#pedir-dias', 'Pedir días'),
				new WidgetButton(WidgetButton::TYPE_MORE, 'javascript:alert(1)', 'Con script'),
				new WidgetButton(WidgetButton::TYPE_MORE, 'https://localhost/index.php/apps/otra', 'Pedir días'),
				new WidgetButton(WidgetButton::TYPE_MORE, 'https://localhost/index.php/apps/otra', ''),
				new WidgetButton(WidgetButton::TYPE_SETUP, '/index.php/apps/recursos_humanos/', '<b>Más</b> & más'),
			]);

		$this->assertSame([
			['text' => 'Pedir días', 'link' => 'https://localhost/index.php/apps/recursos_humanos/#pedir-dias'],
			['text' => '<b>Más</b> & más', 'link' => '/index.php/apps/recursos_humanos/'],
		], $this->service->getBlock('sample-staff', 'recursos_humanos-mis-dias', 3)['buttons']);
	}

	/** Buttons are another app's code: when it throws, the block keeps the rest and the log names the widget. */
	public function testAWidgetWhoseButtonsThrowKeepsItsItems(): void {
		$this->widgetWithButtons()->method('getWidgetButtons')->willThrowException(new \Error('no route'));
		$this->logger->expects($this->once())
			->method('warning')
			->with($this->anything(), ['widgetId' => 'recursos_humanos-mis-dias', 'error' => 'no route']);

		$block = $this->service->getBlock('sample-staff', 'recursos_humanos-mis-dias', 3);

		$this->assertSame(['Feriado legal'], array_column($block['items'], 'title'));
		$this->assertSame([], $block['buttons']);
	}

	/** The block shows at most its count, even when a widget answers more than it was asked for. */
	public function testAWidgetAnsweringMoreThanTheCountIsCutToIt(): void {
		$widget = $this->createMock(IAPIWidgetV2::class);
		$widget->method('getId')->willReturn('files-favorites');
		$widget->method('getItemsV2')->willReturn(new WidgetItems([
			new WidgetItem('a.txt'),
			new WidgetItem('b.txt'),
			new WidgetItem('c.txt'),
		]));
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$block = $this->service->getBlock('sample-staff', 'files-favorites', 2);

		$this->assertSame(['a.txt', 'b.txt'], array_column($block['items'], 'title'));
	}

	/** The manager's getItemsV2 limit is the block's item count, not the widget's own default. */
	public function testTheItemCountReachesTheWidget(): void {
		$widget = $this->createMock(IAPIWidgetV2::class);
		$widget->method('getId')->willReturn('files-favorites');
		$widget->expects($this->once())
			->method('getItemsV2')
			->with('sample-jefatura', null, 20)
			->willReturn(new WidgetItems([]));
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$this->service->getBlock('sample-jefatura', 'files-favorites', 20);
	}

	/** An event as Calendario's widget answers it: its UID is in the link. */
	private function event(string $uid, string $title): WidgetItem {
		return new WidgetItem($title, 'en 3 días', 'http://localhost/index.php/apps/calendar/?objectId=' . rawurlencode($uid));
	}

	/**
	 * Calendario's widget over $events, soonest first: it cuts them to the limit it is asked for, and has its
	 * sentence for no events when none is left. $limits collects each limit it was asked for.
	 *
	 * @param class-string<IWidget> $api the item API it has
	 */
	private function calendario(array $events, array &$limits = [], string $api = IAPIWidgetV2::class): void {
		$widget = $this->createMock($api);
		$widget->method('getId')->willReturn('calendar');
		$cut = static function (string $userId, ?string $since, int $limit) use ($events, &$limits): array {
			$limits[] = $limit;
			return array_slice($events, 0, $limit);
		};
		if ($api === IAPIWidget::class) {
			$widget->method('getItems')->willReturnCallback($cut);
		} else {
			$widget->method('getItemsV2')->willReturnCallback(static function (...$asked) use ($cut): WidgetItems {
				$items = $cut(...$asked);
				return new WidgetItems($items, $items === [] ? self::NO_EVENTS : '');
			});
		}
		$this->manager->method('getWidgets')->willReturn([$widget]);
	}

	/** The health days' link answers yearly all-day events: UID => days from today. */
	private function healthDaysIn(array $days): void {
		$feed = new VCalendar();
		foreach ($days as $uid => $in) {
			$feed->add('VEVENT', ['UID' => $uid, 'SUMMARY' => 'Día de muestra', 'RRULE' => 'FREQ=YEARLY'])
				->add('DTSTART', gmdate('Ymd', strtotime("+{$in} days")), ['VALUE' => 'DATE']);
		}
		$this->client->method('get')
			->with(self::HEALTH_DAYS)
			->willReturn($this->createConfiguredMock(IResponse::class, ['getBody' => $feed->serialize()]));
	}

	/** Whoever has the health days' calendar sees meetings alone, as many as the block holds, told by UID and never by title. */
	#[DataProvider('itemApis')]
	public function testCalendariosBlockLeavesTheHealthDaysOutAndFillsWithMeetings(string $api): void {
		$this->healthDaysIn(['dia-1' => 1, 'día 2+a@seam' => 2, 'dia-3' => 3, 'dia-14' => 14]);
		$this->calendario([
			$this->event('dia-1', 'Día Mundial de la Polio'),
			$this->event('día 2+a@seam', 'Día de la Salud Bucal'),
			$this->event('dia-3', 'Día de la Psoriasis'),
			$this->event('dia-3', 'Día de la Psoriasis, copiado a un calendario propio'),
			$this->event('propio-1', 'Día Mundial de la Polio'),
			$this->event('dia-14', 'Día a dos semanas'),
			new WidgetItem('Sin enlace'),
			$this->event('propio-2', 'Reunión de sector'),
			$this->event('propio-3', 'Consejo técnico'),
		], api: $api);

		$block = $this->service->getBlock('sample-jefatura', 'calendar', 3);

		$this->assertSame(['Día Mundial de la Polio', 'Sin enlace', 'Reunión de sector'], array_column($block['items'], 'title'));
		$this->assertStringEndsWith('objectId=propio-1', $block['items'][0]['link']);
		$this->assertSame('', $block['emptyText']);
	}

	public static function itemApis(): array {
		return ['V2' => [IAPIWidgetV2::class], 'V1' => [IAPIWidget::class]];
	}

	/** Health days alone leave the block empty, with Calendario's own sentence for no events. */
	public function testACalendarWithHealthDaysAloneReadsAsEmpty(): void {
		$this->healthDaysIn(['dia-1' => 1]);
		$this->calendario([$this->event('dia-1', 'Día Mundial de la Polio')]);

		$block = $this->service->getBlock('sample-jefatura', 'calendar', 3);

		$this->assertSame([], $block['items']);
		$this->assertSame(self::NO_EVENTS, $block['emptyText']);
	}

	/** The V1 item API has no sentence for no events. */
	public function testAV1CalendarWithHealthDaysAloneHasNoEmptyText(): void {
		$this->healthDaysIn(['dia-1' => 1]);
		$this->calendario([$this->event('dia-1', 'Día Mundial de la Polio')], api: IAPIWidget::class);

		$block = $this->service->getBlock('sample-jefatura', 'calendar', 3);

		$this->assertSame([], $block['items']);
		$this->assertSame('', $block['emptyText']);
	}

	/** With no link stored the block is the widget's own answer, and nothing is fetched. */
	public function testWithoutTheHealthDaysLinkCalendariosBlockShowsWhatTheWidgetGives(): void {
		$this->client->expects($this->never())->method('get');
		$limits = [];
		$this->calendario([$this->event('dia-1', 'Día Mundial de la Polio'), $this->event('propio-1', 'Reunión de sector')], $limits);

		$block = $this->serviceWithLink('')->getBlock('sample-jefatura', 'calendar', 1);

		$this->assertSame(['Día Mundial de la Polio'], array_column($block['items'], 'title'));
		$this->assertSame([1], $limits);
	}

	/** Another app's block never waits for the health days. */
	public function testAnotherAppsBlockReadsNoHealthDays(): void {
		$this->client->expects($this->never())->method('get');
		$this->widgetWithButtons();

		$this->assertCount(1, $this->service->getBlock('sample-jefatura', 'recursos_humanos-mis-dias', 3)['items']);
	}

	/** Health days that cannot be read cost three seconds at most, and the block shows what the widget gives. */
	#[DataProvider('unreadableFeeds')]
	public function testUnreadableHealthDaysLeaveWhatTheWidgetGives(string $link, ?string $body, array $timeLimits): void {
		$asked = [];
		$this->client->method('get')->willReturnCallback(function (string $url, array $options) use ($body, &$asked): IResponse {
			$asked[] = $options['timeout'];
			return $body === null ? throw new \RuntimeException('timed out') : $this->createConfiguredMock(IResponse::class, ['getBody' => $body]);
		});
		$limits = [];
		$this->calendario([$this->event('dia-1', 'Día Mundial de la Polio'), $this->event('propio-1', 'Reunión de sector')], $limits);

		$block = $this->serviceWithLink($link)->getBlock('sample-jefatura', 'calendar', 1);

		$this->assertSame(['Día Mundial de la Polio'], array_column($block['items'], 'title'));
		$this->assertSame([1], $limits);
		$this->assertSame($timeLimits, $asked);
	}

	public static function unreadableFeeds(): array {
		return [
			'the server does not answer' => [self::HEALTH_DAYS, null, [3]],
			'the answer is no calendar' => [self::HEALTH_DAYS, '<html></html>', [3]],
			'the address is refused' => ['http://127.0.0.1/cal.ics', null, []],
		];
	}

	/** A widget id the manager holds nothing for answers nothing: the block hides. */
	public function testAnUnregisteredWidgetIdServesNothing(): void {
		$widget = $this->createMock(IAPIWidgetV2::class);
		$widget->method('getId')->willReturn('files-favorites');
		$widget->expects($this->never())->method('getItemsV2');
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$this->assertNull($this->service->getBlock('sample-staff', 'no-such-widget', 3));
	}

	/** The V1 item API has no empty text, and the block still cuts to its count. */
	public function testAV1WidgetServesItsItemsCutToTheCountWithNoEmptyText(): void {
		$widget = $this->createMock(IAPIWidget::class);
		$widget->method('getId')->willReturn('recommendations');
		$widget->expects($this->once())
			->method('getItems')
			->with('sample-staff', null, 1)
			->willReturn([new WidgetItem('a.txt'), new WidgetItem('b.txt')]);
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$block = $this->service->getBlock('sample-staff', 'recommendations', 1);

		$this->assertSame(['a.txt'], array_column($block['items'], 'title'));
		$this->assertSame('', $block['emptyText']);
	}

	public function testTheV2ItemApiWinsWhenAWidgetHasBoth(): void {
		$widget = $this->createMock(BothItemApis::class);
		$widget->method('getId')->willReturn('user_status');
		$widget->expects($this->never())->method('getItems');
		$widget->method('getItemsV2')->willReturn(new WidgetItems([new WidgetItem('v2')], 'vacío'));
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$block = $this->service->getBlock('sample-staff', 'user_status', 3);

		$this->assertSame(['v2'], array_column($block['items'], 'title'));
		$this->assertSame('vacío', $block['emptyText']);
	}

	/** A registered widget with neither item API has nothing to show: the block hides. */
	public function testAWidgetWithoutAnItemApiServesNothing(): void {
		$widget = $this->createMock(IWidget::class);
		$widget->method('getId')->willReturn('files-favorites');
		$this->manager->method('getWidgets')->willReturn([$widget]);

		$this->assertNull($this->service->getBlock('sample-staff', 'files-favorites', 3));
	}

	/** A widget the manager already dropped — not enabled for the viewer, or a conditional one that is off (IConditionalWidget) — is simply not in the list. */
	public function testAWidgetTheManagerDroppedServesNothing(): void {
		$this->manager->method('getWidgets')->willReturn([]);

		$this->assertNull($this->service->getBlock('sample-staff', 'files-favorites', 3));
	}

	/** The picker's list: every registered widget, by title, whatever its item APIs. */
	public function testTheListHasEveryRegisteredWidgetOrderedByTitle(): void {
		$plain = $this->createMock(IWidget::class);
		$plain->method('getId')->willReturn('plain');
		$plain->method('getTitle')->willReturn('Zona sin elementos');
		$v2 = $this->createMock(IAPIWidgetV2::class);
		$v2->method('getId')->willReturn('files-favorites');
		$v2->method('getTitle')->willReturn('Archivos favoritos');
		$this->manager->method('getWidgets')->willReturn(['plain' => $plain, 'files-favorites' => $v2]);

		$this->assertSame([
			['id' => 'files-favorites', 'title' => 'Archivos favoritos'],
			['id' => 'plain', 'title' => 'Zona sin elementos'],
		], $this->service->listWidgets());
	}
}
