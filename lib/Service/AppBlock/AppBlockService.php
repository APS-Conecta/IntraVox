<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Service\AppBlock;

use OCA\IntraVox\Service\Sanitize\UrlSanitizer;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetItem;
use Psr\Log\LoggerInterface;

/**
 * An app block's content (spec IntraVox#34 «App block»): what an installed app's
 * dashboard widget shows one viewer, read through core's widget manager — which
 * lives in core, so it answers with the Dashboard app off. The V2 item API
 * when the widget has it, the V1 one otherwise.
 */
class AppBlockService {

	public function __construct(
		private IManager $dashboardManager,
		private UrlSanitizer $urlSanitizer,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The editor's picker: every widget the manager holds for the session's user, those
	 * without an item API too — their block renders nothing.
	 *
	 * @return list<array{id: string, title: string}> by title
	 */
	public function listWidgets(): array {
		$widgets = [];
		foreach ($this->dashboardManager->getWidgets() as $widget) {
			$widgets[] = ['id' => $widget->getId(), 'title' => $widget->getTitle()];
		}
		usort($widgets, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));
		return $widgets;
	}

	/**
	 * @param string $userId the viewer the items are for
	 * @param string $widgetId the dashboard widget's id (OCP\Dashboard\IWidget::getId())
	 * @param int $count the most items the block shows
	 * @return array{items: list<array<string, string>>, emptyText: string, title: string, url: string, buttons: list<array{text: string, link: string}>}|null the widget's items, empty text, title, URL and buttons for the viewer; null when the widget is registered nowhere, unavailable to the viewer or without an item API — which is the block hiding; a V1 widget's empty text is empty, its API has none
	 */
	public function getBlock(string $userId, string $widgetId, int $count): ?array {
		foreach ($this->dashboardManager->getWidgets() as $widget) {
			if ($widget->getId() !== $widgetId) {
				continue;
			}
			// The manager has already dropped every widget its owning app
			// disabled for this user and every conditional one that is off
			// (OC\Dashboard\Manager::loadLazyPanels), so whatever it returns
			// is available to the viewer.
			if ($widget instanceof IAPIWidgetV2) {
				$answer = $widget->getItemsV2($userId, null, $count);
				$items = $answer->getItems();
				$emptyText = $answer->getEmptyContentMessage();
			} elseif ($widget instanceof IAPIWidget) {
				$items = $widget->getItems($userId, null, $count);
				$emptyText = '';
			} else {
				return null;
			}
			return [
				// Cut here too: a widget may answer more than it was asked for. An item whose address is unsafe keeps its text, without the link.
				'items' => array_map(
					fn (WidgetItem $item): array => array_replace($item->jsonSerialize(), ['link' => $this->urlSanitizer->sanitize($item->getLink())]),
					array_slice($items, 0, $count),
				),
				'emptyText' => $emptyText,
				'title' => $widget->getTitle(),
				'url' => $this->urlSanitizer->sanitize($widget->getUrl() ?? ''),
				'buttons' => $this->buttons($widget, $userId),
			];
		}
		return null;
	}

	/**
	 * @return list<array{text: string, link: string}> the widget's buttons a link can show: each with a text of its own and a safe address
	 */
	private function buttons(IWidget $widget, string $userId): array {
		if (!$widget instanceof IButtonWidget) {
			return [];
		}
		$buttons = [];
		try {
			foreach ($widget->getWidgetButtons($userId) as $button) {
				$text = $button->getText();
				$link = $this->urlSanitizer->sanitize($button->getLink());
				if ($text !== '' && $link !== '' && !in_array($text, array_column($buttons, 'text'), true)) {
					$buttons[] = ['text' => $text, 'link' => $link];
				}
			}
		} catch (\Throwable $e) {
			// Another app's code: its failure costs the buttons, never the block.
			$this->logger->warning('IntraVox: Failed to read a dashboard widget\'s buttons', [
				'widgetId' => $widget->getId(),
				'error' => $e->getMessage(),
			]);
		}
		return $buttons;
	}
}
