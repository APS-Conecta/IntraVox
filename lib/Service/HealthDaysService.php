<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Calendar;
use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\Site\SiteService;
use OCP\IConfig;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * The suite's health days in a person's Calendario (IntraVox#229). OCP has no way to share a
 * calendar, so this service, and it alone, calls Nextcloud's private CalDAV classes.
 */
class HealthDaysService {
	public function __construct(
		private CalDavBackend $calDav,
		private IConfig $config,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Shares the calendar of the link the site command keeps with this account, read only.
	 *
	 * @throws \Exception when the calendar is not in the person's Calendario afterwards
	 */
	public function addFor(string $userId): void {
		// …/public-calendars/<token>?export
		$link = $this->config->getAppValue(Application::APP_ID, SiteService::EFEMERIDES_KEY, '');
		$healthDays = $this->calDav->getPublicCalendar(basename((string)parse_url($link, PHP_URL_PATH)));
		if ($this->has($userId, $healthDays)) {
			// A read-only share would take the write access of whoever edits it.
			return;
		}
		$this->calDav->updateShares(
			new Calendar($this->calDav, $healthDays, $this->l10n, $this->config, $this->logger),
			[['href' => "principal:principals/users/$userId", 'readOnly' => true]],
			[],
		);
		// updateShares() leaves out an account it does not accept, without an error.
		if (!$this->has($userId, $healthDays)) {
			throw new \RuntimeException('Nextcloud did not share the health days');
		}
	}

	/** @phpstan-impure updateShares() changes the answer */
	private function has(string $userId, array $calendar): bool {
		return in_array($calendar['id'], array_column($this->calDav->getCalendarsForUser("principals/users/$userId"), 'id'));
	}
}
