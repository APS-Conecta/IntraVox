<?php

declare(strict_types=1);

namespace OCA\IntraVox\Service;

use OCA\IntraVox\Service\Sanitize\OutboundRequest;
use OCA\IntraVox\Service\Sanitize\OutboundUrlValidator;
use OCA\IntraVox\Service\Sanitize\OwnOrigin;
use OCP\Http\Client\IClientService;
use OCP\ICacheFactory;
use OCP\ICache;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Fetches and parses external ICS calendar feeds.
 * Events are cached and returned in the same format as CalendarService.
 */
class ExternalIcsService {
    private const CACHE_TTL = 1800; // 30 minutes
    private const HTTP_TIMEOUT = 10;
    private const MAX_RESPONSE_SIZE = 1048576; // 1 MB

    private ?ICache $cache = null;

    public function __construct(
        private IClientService $httpClient,
        private ICacheFactory $cacheFactory,
        private LoggerInterface $logger,
        private OutboundUrlValidator $urlValidator,
        private OwnOrigin $ownOrigin,
    ) {
        if ($this->cacheFactory->isAvailable()) {
            $this->cache = $this->cacheFactory->createDistributed('intravox-ics');
        }
    }

    /**
     * Fetch events from an external ICS URL within a time range.
     *
     * @param string $url URL to an ICS feed: https, or the instance's own origin
     * @param \DateTimeImmutable $rangeStart
     * @param \DateTimeImmutable $rangeEnd
     * @param int $timeout the most seconds the fetch may take
     * @return array List of events in CalendarService format
     */
    public function getEvents(string $url, \DateTimeImmutable $rangeStart, \DateTimeImmutable $rangeEnd, int $timeout = self::HTTP_TIMEOUT): array {
        $this->validateUrl($url);

        $icsData = $this->fetchIcs($url, $timeout);
        if ($icsData === null) {
            return [];
        }

        return $this->parseIcs($icsData, $rangeStart, $rangeEnd, $url);
    }

    /**
     * Fetch ICS data with caching.
     */
    private function fetchIcs(string $url, int $timeout): ?string {
        $cacheKey = 'ics_' . md5($url);

        if ($this->cache !== null) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            $response = OutboundRequest::get($this->httpClient->newClient(), $url, [
                'timeout' => $timeout,
                'nextcloud' => ['allow_local_address' => $this->ownOrigin->matches($url)],
                'headers' => [
                    'Accept' => 'text/calendar, application/calendar+json',
                    'User-Agent' => 'IntraVox/1.0 (Nextcloud Calendar Widget)',
                ],
            ], $this->validateUrl(...));

            $body = $response->getBody();
            if (strlen($body) > self::MAX_RESPONSE_SIZE) {
                $this->logger->warning('IntraVox: ICS feed too large', ['url' => $this->maskUrl($url)]);
                return null;
            }

            if ($this->cache !== null) {
                $this->cache->set($cacheKey, $body, self::CACHE_TTL);
            }

            return $body;
        } catch (\Exception $e) {
            $this->logger->error('IntraVox: Failed to fetch ICS feed', [
                'url' => $this->maskUrl($url),
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Parse ICS data into event arrays, expanding recurring events.
     */
    private function parseIcs(string $icsData, \DateTimeImmutable $rangeStart, \DateTimeImmutable $rangeEnd, string $sourceUrl): array {
        try {
            $vcalendar = Reader::read($icsData);
            if (!$vcalendar instanceof VCalendar) {
                return [];
            }

            $calendarName = (string) ($vcalendar->{'X-WR-CALNAME'} ?? parse_url($sourceUrl, PHP_URL_HOST) ?? '');
            $sourceBaseUrl = parse_url($sourceUrl, PHP_URL_SCHEME) . '://' . parse_url($sourceUrl, PHP_URL_HOST);

            // Expand recurring events
            $vcalendar = $vcalendar->expand(
                new \DateTime($rangeStart->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')),
                new \DateTime($rangeEnd->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'))
            );

            $events = [];
            foreach ($vcalendar->VEVENT ?? [] as $vevent) {
                $eventClass = strtoupper((string) ($vevent->CLASS ?? 'PUBLIC'));
                if ($eventClass === 'PRIVATE' || $eventClass === 'CONFIDENTIAL') {
                    continue;
                }

                $event = [
                    'uid' => (string) ($vevent->UID ?? ''),
                    'summary' => (string) ($vevent->SUMMARY ?? ''),
                    'location' => (string) ($vevent->LOCATION ?? ''),
                    'url' => (string) ($vevent->URL ?? '') ?: $this->buildEventUrl($vevent, $sourceBaseUrl),
                    'calendarName' => $calendarName,
                    'calendarColor' => '#6D28D9', // distinct purple for external feeds, AA on white
                    'isExternal' => true,
                ];

                if ($vevent->DTSTART) {
                    $dt = $vevent->DTSTART->getDateTime();
                    $event['start'] = $dt->format('c');
                    $event['isAllDay'] = !$vevent->DTSTART->hasTime();
                }

                if ($vevent->DTEND) {
                    $event['end'] = $vevent->DTEND->getDateTime()->format('c');
                } elseif ($vevent->DURATION && isset($dt)) {
                    $event['end'] = $dt->add($vevent->DURATION->getDateInterval())->format('c');
                }

                $event['uid'] = $event['uid'] . '-' . ($event['start'] ?? '');
                $events[] = $event;
            }

            return $events;
        } catch (\Exception $e) {
            $this->logger->warning('IntraVox: Failed to parse ICS feed', [
                'url' => $this->maskUrl($sourceUrl),
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /** Brightspace and Moodle event UIDs (the patterns below) map to their event pages; anything else, the feed's base URL. */
    private function buildEventUrl(\Sabre\VObject\Component\VEvent $vevent, string $sourceBaseUrl): string {
        $uid = (string) ($vevent->UID ?? '');
        $host = parse_url($sourceBaseUrl, PHP_URL_HOST) ?? '';

        // Brightspace: "6606-70434@hetrynow.brightspace.com"
        if (preg_match('/^(\d+)-(\d+)@(.+)$/', $uid, $m) && str_contains($m[3], $host)) {
            return $sourceBaseUrl . '/d2l/le/calendar/' . $m[1] . '/event/' . $m[2] . '/detailsview';
        }

        // Moodle: "6@moodle.rikdekker.nl"
        if (preg_match('/^(\d+)@(.+)$/', $uid, $m) && str_contains($m[2], $host)) {
            $timestamp = '';
            if ($vevent->DTSTART) {
                $timestamp = '&time=' . $vevent->DTSTART->getDateTime()->getTimestamp();
            }
            return $sourceBaseUrl . '/calendar/view.php?view=day' . $timestamp . '#event_' . $m[1];
        }

        return $sourceBaseUrl;
    }

    /**
     * HTTPS only, except the instance's own origin: a published calendar link
     * of this instance is its own to fetch (OwnOrigin, IntraVox#52). Delegated
     * to OutboundUrlValidator — this used to be a second, weaker copy.
     */
    private function validateUrl(string $url): void {
        if ($this->ownOrigin->matches($url)) {
            return;
        }
        $this->urlValidator->validate($url, OutboundUrlValidator::SCHEMES_HTTPS_ONLY, 'ICS URL');
    }

    /**
     * Mask URL for logging (hide tokens in query strings).
     */
    private function maskUrl(string $url): string {
        $parsed = parse_url($url);
        return ($parsed['scheme'] ?? '') . '://' . ($parsed['host'] ?? '') . ($parsed['path'] ?? '') . '?***';
    }
}
