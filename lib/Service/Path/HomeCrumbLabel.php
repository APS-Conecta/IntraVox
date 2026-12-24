<?php

/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\IntraVox\Service\Path;

/** The label of a breadcrumb's first entry, the homepage, for a signed-in viewer and a public share. */
final class HomeCrumbLabel {

    /**
     * The title of the menu entry that points at the homepage, at any depth (an
     * editor's custom label), else the page's own title, else 'Home'.
     *
     * @param mixed $navData navigation.json, decoded
     */
    public static function of(mixed $navData, string $homepageId, ?string $homepageTitle): string {
        $items = is_array($navData) ? ($navData['items'] ?? []) : [];
        return self::menuTitle($items, $homepageId) ?? (($homepageTitle ?? '') !== '' ? $homepageTitle : 'Home');
    }

    private static function menuTitle(mixed $items, string $uniqueId): ?string {
        foreach (is_array($items) ? $items : [] as $item) {
            $label = $item['title'] ?? null;
            if (($item['uniqueId'] ?? $item['pageId'] ?? null) === $uniqueId && is_string($label) && $label !== '') {
                return $label;
            }
            $title = self::menuTitle($item['children'] ?? [], $uniqueId);
            if ($title !== null) {
                return $title;
            }
        }
        return null;
    }
}
