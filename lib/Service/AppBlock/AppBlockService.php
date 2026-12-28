<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntraVox\Service\AppBlock;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\ExternalIcsService;
use OCA\IntraVox\Service\Sanitize\UrlSanitizer;
use OCA\IntraVox\Service\Site\SiteService;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * An app block's content (spec IntraVox#34 «App block»): what an installed app's
 * dashboard widget shows one viewer, read through core's widget manager — which
 * lives in core, so it answers with the Dashboard app off. The V2 item API
 * when the widget has it, the V1 one otherwise.
 */
class AppBlockService {
	/** Calendario's dashboard widget: the next 14 days of every calendar the viewer has. */
	private const CALENDAR_WIDGET = 'calendar';

	/** The most seconds Calendario's block waits for the health days. */
	private const HEALTH_DAYS_TIMEOUT = 3;

	public function __construct(
		private IManager $dashboardManager,
		private UrlSanitizer $urlSanitizer,
		private LoggerInterface $logger,
		private IConfig $config,
		private ExternalIcsService $externalIcsService,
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
			$healthDays = $widgetId === self::CALENDAR_WIDGET ? $this->healthDays() : [];
			// The widget cuts to its limit itself: a health day left out later would have taken a meeting's place.
			$limit = $healthDays === [] ? $count : PHP_INT_MAX;
			// The manager has already dropped every widget its owning app
			// disabled for this user and every conditional one that is off
			// (OC\Dashboard\Manager::loadLazyPanels), so whatever it returns
			// is available to the viewer.
			if ($widget instanceof IAPIWidgetV2) {
				$answer = $widget->getItemsV2($userId, null, $limit);
				$items = $answer->getItems();
				$emptyText = $answer->getEmptyContentMessage();
			} elseif ($widget instanceof IAPIWidget) {
				$items = $widget->getItems($userId, null, $limit);
				$emptyText = '';
			} else {
				return null;
			}
			if ($healthDays !== []) {
				$items = array_filter($items, static fn (WidgetItem $item): bool => !in_array(self::eventUid($item), $healthDays, true));
				if ($items === [] && $emptyText === '' && $widget instanceof IAPIWidgetV2) {
					// The widget had health days to show, so it gave no empty text: asked for no items, it does.
					$emptyText = $widget->getItemsV2($userId, null, 0)->getEmptyContentMessage();
				}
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
	 * The suite's health days, at the public link the site command keeps: whoever has their calendar
	 * in Calendario reads them in their own block, never among the meetings (IntraVox#228).
	 *
	 * @return list<string> the UIDs of those the widget may show; none without the link or when it cannot be read
	 */
	private function healthDays(): array {
		$link = $this->config->getAppValue(Application::APP_ID, SiteService::EFEMERIDES_KEY, '');
		if ($link === '') {
			return [];
		}
		try {
			// A day more than the widget's 14, which it counts from a moment later.
			$events = $this->externalIcsService->getEvents($link, new \DateTimeImmutable(), new \DateTimeImmutable('+15 days'), self::HEALTH_DAYS_TIMEOUT);
		} catch (\Throwable $e) {
			$this->logger->warning('IntraVox: Failed to read the health days', ['error' => $e->getMessage()]);
			return [];
		}
		// getEvents() ends each UID with «-» and the event's start.
		return array_map(static fn (array $event): string => substr($event['uid'], 0, -strlen('-' . ($event['start'] ?? ''))), $events);
	}

	/** The UID in the link of an item of Calendario's widget; null when it has none. */
	private static function eventUid(WidgetItem $item): mixed {
		parse_str((string)parse_url($item->getLink(), PHP_URL_QUERY), $query);
		return $query['objectId'] ?? null;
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
