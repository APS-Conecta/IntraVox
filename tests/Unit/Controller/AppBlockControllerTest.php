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
		$this->service->expects($this->never())->method('getItems');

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
			->method('getItems')
			->with('sample-staff', 'files-favorites', $sent)
			->willReturn([]);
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

	/** The viewer's items answer as the items the block renders. */
	public function testTheItemsAnswerAsTheyWereRead(): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $key === 'count' ? '3' : $default
		);
		$items = [['subtitle' => '', 'title' => 'acta-a.txt']];
		$this->service->method('getItems')->willReturn($items);

		$response = $this->controller('sample-staff')->getItems('files-favorites');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['items' => $items], $response->getData());
	}
}
