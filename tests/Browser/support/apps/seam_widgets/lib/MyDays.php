<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\SeamWidgets;

use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;

/** The viewer's own item under the dashboard widget id «recursos_humanos-mis-dias». */
class MyDays implements IAPIWidgetV2 {

	public function getId(): string {
		return 'recursos_humanos-mis-dias';
	}

	public function getTitle(): string {
		return 'Mis días';
	}

	public function getOrder(): int {
		return 50;
	}

	public function getIconClass(): string {
		return 'icon-category-dashboard';
	}

	public function getUrl(): ?string {
		return null;
	}

	public function load(): void {
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		return new WidgetItems([new WidgetItem('Mis días de muestra', $userId)]);
	}
}
