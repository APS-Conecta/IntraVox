<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Service\AppBlock;

use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IManager;
use OCP\Dashboard\Model\WidgetItem;

/**
 * An app block's items (spec IntraVox#34 «App block»): what an installed app's
 * dashboard widget shows one viewer, read through core's widget manager — which
 * lives in core, so it answers with the Dashboard app off. V2 widgets only
 * here; V1 widgets are IntraVox#48.
 */
class AppBlockService {

	public function __construct(
		private IManager $dashboardManager,
	) {
	}

	/**
	 * @param string $userId the viewer the items are for
	 * @param string $widgetId the dashboard widget's id (OCP\Dashboard\IWidget::getId())
	 * @param int $count how many items the block shows
	 * @return list<array<string, string>> the widget's items (title, subtitle, link, iconUrl), empty when the widget is registered nowhere, unavailable to the viewer or without the V2 item API — which is the block hiding
	 */
	public function getItems(string $userId, string $widgetId, int $count): array {
		foreach ($this->dashboardManager->getWidgets() as $widget) {
			if (!$widget instanceof IAPIWidgetV2 || $widget->getId() !== $widgetId) {
				continue;
			}
			// The manager has already dropped every widget its owning app
			// disabled for this user and every conditional one that is off
			// (OC\Dashboard\Manager::loadLazyPanels), so whatever it returns
			// is available to the viewer.
			return array_map(
				static fn (WidgetItem $item): array => $item->jsonSerialize(),
				$widget->getItemsV2($userId, null, $count)->getItems(),
			);
		}
		return [];
	}
}
