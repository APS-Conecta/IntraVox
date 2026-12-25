<?php
declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Tests\Unit\Service\AppBlock;

use OCA\IntraVox\Service\AppBlock\AppBlockService;
use OCA\IntraVox\Service\Sanitize\UrlSanitizer;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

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
 */
class AppBlockServiceTest extends TestCase {

	private IManager $manager;
	private LoggerInterface $logger;
	private AppBlockService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(IManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new AppBlockService($this->manager, new UrlSanitizer(), $this->logger);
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
