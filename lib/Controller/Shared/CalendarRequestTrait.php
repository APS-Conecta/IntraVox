<?php
declare(strict_types=1);

namespace OCA\IntraVox\Controller\Shared;

/**
 * Calendar-widget request parsing, shared by the authenticated API and the
 * share endpoints. (F6d)
 *
 * Body is verbatim from CalendarController.
 */
trait CalendarRequestTrait {

    /**
     * Parse external ICS URLs from request parameter: shape and the cap of five
     * live here, because this list drives outbound fetches (an SSRF surface) —
     * OutboundUrlValidator clears each URL before it is fetched (https, or the
     * instance's own origin).
     *
     * @return string[] Valid URL shapes (max 5)
     */
    private function parseExternalIcsUrls(string $param): array {
        if (empty($param)) {
            return [];
        }

        $urls = json_decode($param, true);
        if (!is_array($urls)) {
            return [];
        }

        $valid = [];
        foreach (array_slice($urls, 0, 5) as $url) {
            if (is_string($url) && filter_var($url, FILTER_VALIDATE_URL)) {
                $valid[] = $url;
            }
        }

        return $valid;
    }
}
