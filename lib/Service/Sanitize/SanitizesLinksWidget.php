<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Service\Sanitize;

/** The Links widget's part of PageShapeSanitizer, which holds the sanitizers it uses. */
trait SanitizesLinksWidget {

    /** $sanitized with the links widget's items and look, taken from $widget. */
    private function sanitizeLinks(array $widget, array $sanitized): array {
        $sanitized['items'] = [];
        if (isset($widget['items']) && is_array($widget['items'])) {
            foreach ($widget['items'] as $link) {
                $sanitizedLink = [];
                // Preserve title if present
                if (isset($link['title'])) {
                    $sanitizedLink['title'] = $this->sanitizeText($link['title']);
                }
                // Use sanitizeHtml for link text to allow HTML entities and formatting
                $sanitizedLink['text'] = $this->htmlSanitizer->sanitize($link['text'] ?? '');
                $sanitizedLink['url'] = $this->urlSanitizer->sanitize($link['url'] ?? '');
                $sanitizedLink['icon'] = $this->sanitizeText($link['icon'] ?? '');
                // Preserve uniqueId for internal page links
                if (isset($link['uniqueId']) && !empty($link['uniqueId'])) {
                    $sanitizedLink['uniqueId'] = $this->sanitizeText($link['uniqueId']);
                }
                // Preserve target attribute
                if (isset($link['target'])) {
                    $allowedTargets = ['_self', '_blank'];
                    $sanitizedLink['target'] = in_array($link['target'], $allowedTargets) ? $link['target'] : '_self';
                }
                if (isset($link['backgroundColor'])) {
                    $sanitizedLink['backgroundColor'] = $this->colorSanitizer->sanitize($link['backgroundColor']);
                }
                // The group a one-row block lists the link under
                if (isset($link['group'])) {
                    $sanitizedLink['group'] = $this->sanitizeText($link['group']);
                }
                $sanitized['items'][] = $sanitizedLink;
            }
        }
        $sanitized['columns'] = max(1, min((int)($widget['columns'] ?? 2), 4));
        if (isset($widget['layout'])) {
            $allowedLayouts = ['list', 'tiles', 'row'];
            $sanitized['layout'] = in_array($widget['layout'], $allowedLayouts) ? $widget['layout'] : 'list';
        }
        if (isset($widget['backgroundColor'])) {
            $sanitized['backgroundColor'] = $this->colorSanitizer->sanitize($widget['backgroundColor']);
        }
        // The name a one-row block gives its navigation landmark
        if (isset($widget['title'])) {
            $sanitized['title'] = $this->sanitizeText($widget['title']);
        }
        return $sanitized;
    }
}
