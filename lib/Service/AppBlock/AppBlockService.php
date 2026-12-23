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
 * An app block's content (spec IntraVox#34 «App block»): what an installed app's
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
	 * @param int $count the most items the block shows
	 * @return array{items: list<array<string, string>>, emptyText: string, title: string, url: string}|null the widget's items, empty text, title and URL for the viewer; null when the widget is registered nowhere, unavailable to the viewer or without the V2 item API — which is the block hiding
	 */
	public function getBlock(string $userId, string $widgetId, int $count): ?array {
		foreach ($this->dashboardManager->getWidgets() as $widget) {
			if (!$widget instanceof IAPIWidgetV2 || $widget->getId() !== $widgetId) {
				continue;
			}
			// The manager has already dropped every widget its owning app
			// disabled for this user and every conditional one that is off
			// (OC\Dashboard\Manager::loadLazyPanels), so whatever it returns
			// is available to the viewer.
			$answer = $widget->getItemsV2($userId, null, $count);
			return [
				// Cut here too: a widget may answer more than it was asked for.
				'items' => array_map(
					static fn (WidgetItem $item): array => $item->jsonSerialize(),
					array_slice($answer->getItems(), 0, $count),
				),
				'emptyText' => $answer->getEmptyContentMessage(),
				'title' => $widget->getTitle(),
				'url' => $widget->getUrl() ?? '',
			];
		}
		return null;
	}
}
