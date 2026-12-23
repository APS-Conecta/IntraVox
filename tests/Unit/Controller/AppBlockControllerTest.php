<?php
declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Tests\Unit\Controller;

use OCA\IntraVox\Controller\AppBlockController;
use OCA\IntraVox\Service\AppBlock\AppBlockService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/**
 * The app block's own request (spec IntraVox#34 «App block»): what the controller does
 * with the session and the count before the service reads the widget's items — the
 * items themselves are the service's tests (AppBlockServiceTest).
 */
class AppBlockControllerTest extends TestCase {

	private IRequest&\PHPUnit\Framework\MockObject\MockObject $request;
	private AppBlockService&\PHPUnit\Framework\MockObject\MockObject $service;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->service = $this->createMock(AppBlockService::class);
	}

	private function controller(?string $userId): AppBlockController {
		return new AppBlockController('intravox', $this->request, $this->service, $userId);
	}

	/** A request with no session behind it answers 401 and reads no widget. */
	public function testNoSessionAnswers401(): void {
		$this->service->expects($this->never())->method('getBlock');

		$response = $this->controller(null)->getItems('files-favorites');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	/**
	 * The count is the block's config's, clamped to the same 1-20 cap the sanitizer
	 * keeps: a hand-built request can carry anything.
	 *
	 * @dataProvider counts
	 */
	public function testTheCountIsClamped(?string $raw, int $sent): void {
		// The mock answers getParam the way the real one does: the raw value when
		// the request carries it, the default the caller passed (3) when it does not.
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $key === 'count' ? ($raw ?? $default) : $default
		);
		$this->service->expects($this->once())
			->method('getBlock')
			->with('sample-staff', 'files-favorites', $sent)
			->willReturn(null);
		$this->controller('sample-staff')->getItems('files-favorites');
	}

	public static function counts(): array {
		return [
			'omitted means the default of three' => [null, 3],
			'over the cap reads as twenty' => ['9999', 20],
			'under the cap reads as one' => ['-5', 1],
			'junk reads as the floor of one' => ['abc', 1],
		];
	}

	/** The viewer's block answers as it was read. */
	public function testTheBlockAnswersAsItWasRead(): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $key === 'count' ? '3' : $default
		);
		$block = ['items' => [], 'emptyText' => 'No hay favoritos', 'title' => 'Archivos favoritos', 'url' => ''];
		$this->service->method('getBlock')->willReturn($block);

		$response = $this->controller('sample-staff')->getItems('files-favorites');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($block, $response->getData());
	}

	/** A widget nothing serves answers no empty text and no URL: the block hides. */
	public function testAWidgetNothingServesAnswersNoItemsAlone(): void {
		$this->service->method('getBlock')->willReturn(null);

		$response = $this->controller('sample-staff')->getItems('no-such-widget');

		$this->assertSame(['items' => []], $response->getData());
	}

	/** The picker's list is for signed-in accounts: no session answers 401 and reads nothing. */
	public function testNoSessionListsNoWidgets(): void {
		$this->service->expects($this->never())->method('listWidgets');

		$response = $this->controller(null)->getWidgets();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	public function testTheWidgetListAnswersAsItWasRead(): void {
		$widgets = [['id' => 'files-favorites', 'title' => 'Archivos favoritos']];
		$this->service->method('listWidgets')->willReturn($widgets);

		$response = $this->controller('sample-staff')->getWidgets();

		$this->assertSame(['widgets' => $widgets], $response->getData());
	}
}
