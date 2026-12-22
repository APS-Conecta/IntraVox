<?php
declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Tests\Unit\Service\AppBlock;

use OCA\IntraVox\Service\AppBlock\AppBlockService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use PHPUnit\Framework\TestCase;

/**
 * Which dashboard widgets an app block reads (spec IntraVox#34 «App block»).
 *
 * Core's widget manager is the only collaborator, so these tests pin the
 * selection the service makes among its widgets: a registered V2 widget serves
 * its items, empty text, title and URL for the viewer, and anything else — an id registered nowhere, or a
 * widget without the V2 item API, which is V1 widgets (IntraVox#48) — answers
 * null, which is the block hiding.
 */
class AppBlockServiceTest extends TestCase {

	private IManager $manager;
	private AppBlockService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(IManager::class);
		$this->service = new AppBlockService($this->manager);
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

	/** A registered widget without the V2 item API (a V1 widget) answers nothing: V1 is IntraVox#48. */
	public function testAV1WidgetServesNothing(): void {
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
}
