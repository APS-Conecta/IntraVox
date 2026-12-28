<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Controller;

use OCA\IntraVox\Service\HealthDaysService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** «Agregar a mi calendario», in the health days' block (IntraVox#229). */
class HealthDaysController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private HealthDaysService $healthDays,
		private LoggerInterface $logger,
		private ?string $userId = null,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Put the health days in the Calendario of the session's account
	 *
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function add(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => 'Authentication required'], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->healthDays->addFor($this->userId);
			return new DataResponse(['success' => true]);
		} catch (\Exception $e) {
			// The class alone: a message may hold the link's token.
			$this->logger->warning('IntraVox: Failed to add the health days to a calendar', ['error' => $e::class]);
			return new DataResponse(['error' => 'Failed to add the health days'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
