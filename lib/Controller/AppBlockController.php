<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Controller;

use OCA\IntraVox\Service\AppBlock\AppBlockService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * The app block's own request (spec IntraVox#34 «App block»): one block's
 * items, loaded after the page renders, for the viewer whose session asked.
 */
class AppBlockController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private AppBlockService $appBlockService,
		private ?string $userId = null,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the dashboard widgets an app block can show
	 *
	 * Answers `{widgets: [{id, title}]}`, or 401 when no session asked.
	 *
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getWidgets(): DataResponse {
		if ($this->userId === null) {
			return $this->unauthorized();
		}

		return new DataResponse(['widgets' => $this->appBlockService->listWidgets()]);
	}

	/**
	 * Get the items of one dashboard widget for the current user
	 *
	 * Answers `{items, emptyText, title, url, buttons}` with what the widget shows the
	 * viewer, `{items: []}` alone when nothing serves this viewer, or 401 when
	 * no session asked.
	 *
	 * @param string $widgetId the dashboard widget's id (OCP\Dashboard\IWidget::getId())
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getItems(string $widgetId): DataResponse {
		if ($this->userId === null) {
			return $this->unauthorized();
		}

		$count = max(1, min((int) $this->request->getParam('count', 3), 20));

		return new DataResponse(
			$this->appBlockService->getBlock($this->userId, $widgetId, $count) ?? ['items' => []]
		);
	}

	private function unauthorized(): DataResponse {
		return new DataResponse(['error' => 'Authentication required'], Http::STATUS_UNAUTHORIZED);
	}
}
