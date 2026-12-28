<?php

declare(strict_types=1);

namespace OCA\IntraVox\Service;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\Site\SiteService;
use OCP\Calendar\IManager;
use OCP\Calendar\ICalendar;
use OCP\IConfig;
use OCP\IDateTimeZone;
use Psr\Log\LoggerInterface;
use Sabre\VObject\DateTimeParser;

class CalendarService {
    public function __construct(
        private IManager $calendarManager,
        private ExternalIcsService $externalIcsService,
        private LoggerInterface $logger,
        private IConfig $config,
        private IDateTimeZone $timeZone,
    ) {
    }

    /**
     * Get all calendars for a user (personal + shared, excluding ICS subscriptions).
     * ICS subscriptions are handled separately via the external ICS URL feature.
     */
    public function getCalendarsForUser(string $userId): array {
        $principalUri = 'principals/users/' . $userId;
        $calendars = $this->calendarManager->getCalendarsForPrincipal($principalUri);

        return array_values(array_filter(array_map(function (ICalendar $calendar) {
            if ($calendar->isDeleted()) {
                return null;
            }
            if (method_exists($calendar, 'isEnabled') && $calendar->isEnabled() === false) {
                return null;
            }
            // Hide ICS subscriptions — these are managed via the external ICS URL field instead
            if (str_contains(get_class($calendar), 'Subscription')) {
                return null;
            }

            return [
                'id' => $calendar->getKey(),
                'uri' => $calendar->getUri(),
                'displayName' => $calendar->getDisplayName() ?? $calendar->getUri(),
                'color' => self::sanitizeColor($calendar->getDisplayColor() ?? '#0082c9'),
                'isReadOnly' => $calendar->getPermissions() === 1,
            ];
        }, $calendars)));
    }

    /**
     * Validate and sanitize a color value to prevent CSS injection
     */
    private static function sanitizeColor(string $color): string {
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)) {
            return $color;
        }
        return '#0082c9';
    }

    /**
     * Get events from multiple calendars within a time range, merged and sorted.
     * Works with both regular calendars and ICS subscriptions.
     * A block that reads the suite's health days alone shows those of $rangeStart's day and later
     * first, and what is already under way in the places left (IntraVox#227).
     * An all-day event is measured against the hour each end of the range was written with: from 22:00-03:00, today's
     * stays although UTC is on the next date, and from 01:00Z it does not (IntraVox#240).
     *
     * @param string $userId
     * @param string[] $calendarKeys Calendar keys (from getKey())
     * @param \DateTimeImmutable $rangeStart
     * @param \DateTimeImmutable $rangeEnd
     * @param int $limit
     * @return array
     */
    public function getEvents(string $userId, array $calendarKeys, \DateTimeImmutable $rangeStart, \DateTimeImmutable $rangeEnd, int $limit = 5, array $externalIcsUrls = []): array {
        $principalUri = 'principals/users/' . $userId;
        $calendars = $this->calendarManager->getCalendarsForPrincipal($principalUri);

        // Build map of key => ICalendar
        $calendarMap = [];
        foreach ($calendars as $calendar) {
            $calendarMap[$calendar->getKey()] = $calendar;
        }

        $healthDays = $calendarKeys === [] && $externalIcsUrls === [$this->config->getAppValue(Application::APP_ID, SiteService::EFEMERIDES_KEY, '')];
        if ($healthDays) {
            $today = $rangeStart->setTimezone($this->timeZone->getTimeZone())->setTime(0, 0);
            // All-day events begin and end at 00:00 UTC here: from there, today's stay until the person's midnight.
            $rangeStart = new \DateTimeImmutable($today->format('Y-m-d'), new \DateTimeZone('UTC'));
        }

        // All-day events begin and end at 00:00 UTC here, so their range is the same hours in UTC; the search covers both ranges.
        $utc = new \DateTimeZone('UTC');
        [$allDayStart, $allDayEnd] = array_map(fn($at) => new \DateTimeImmutable($at->format('Y-m-d H:i:s.u'), $utc), [$rangeStart, $rangeEnd]);
        $searchStart = min($rangeStart, $allDayStart)->setTimezone($utc);
        $searchEnd = max($rangeEnd, $allDayEnd)->setTimezone($utc);

        $allEvents = [];

        foreach ($calendarKeys as $key) {
            if (!isset($calendarMap[$key])) {
                continue;
            }

            $calendar = $calendarMap[$key];
            if ($calendar->isDeleted()) {
                continue;
            }

            try {
                // No limit: Nextcloud applies it in the order the events were saved, not by date (IntraVox#251).
                $results = $calendar->search('', [], [
                    'timerange' => [
                        'start' => $searchStart,
                        'end' => $searchEnd,
                    ],
                ]);

                $calendarColor = self::sanitizeColor($calendar->getDisplayColor() ?? '#0082c9');
                $calendarName = $calendar->getDisplayName() ?? '';

                foreach ($results as $result) {
                    foreach ($result['objects'] as $object) {
                        $events = $this->parseSearchResult($object, $calendarColor, $calendarName);
                        array_push($allEvents, ...$events);
                    }
                }
            } catch (\Exception $e) {
                $this->logger->error('IntraVox: Failed to search calendar', [
                    'calendarKey' => $key,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Fetch events from external ICS feeds
        foreach ($externalIcsUrls as $icsUrl) {
            try {
                $icsEvents = $this->externalIcsService->getEvents($icsUrl, $searchStart, $searchEnd);
                $allEvents = array_merge($allEvents, $icsEvents);
            } catch (\Exception $e) {
                $this->logger->warning('IntraVox: Failed to fetch external ICS', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $allEvents = array_filter($allEvents, function (array $event) use ($rangeStart, $rangeEnd, $allDayStart, $allDayEnd): bool {
            [$from, $to] = $event['isAllDay'] ? [$allDayStart, $allDayEnd] : [$rangeStart, $rangeEnd];
            $end = $event['end'] ?? $event['start'] . ($event['isAllDay'] ? ' +1 day' : '');
            return new \DateTimeImmutable($event['start']) < $to && new \DateTimeImmutable($end) > $from;
        });

        // Sort by start date ascending: an all-day event starts at the midnight of the clock $rangeStart was written with, before an event with that hour (IntraVox#252).
        $starts = array_map(fn(array $event) => new \DateTimeImmutable($event['isAllDay'] ? substr($event['start'], 0, 19) : $event['start'], $rangeStart->getTimezone()), $allEvents);
        uksort($allEvents, fn($a, $b) => [$starts[$a], !$allEvents[$a]['isAllDay']] <=> [$starts[$b], !$allEvents[$b]['isAllDay']]);
        if ($healthDays) {
            // The feed is read from 00:00 UTC, the evening before in Chile: leave out what ended by the person's midnight.
            $allEvents = array_filter($allEvents, fn(array $event): bool => $event['isAllDay'] || new \DateTimeImmutable($event['end'] ?? $event['start']) > $today);
            $began = fn(array $event): bool => new \DateTimeImmutable($event['start']) < ($event['isAllDay'] ? $rangeStart : $today);
            usort($allEvents, fn($a, $b) => $began($a) <=> $began($b));
        }

        return array_slice($allEvents, 0, $limit);
    }

    /**
     * Parse a search result object into event arrays.
     */
    private function parseSearchResult(array $object, string $calendarColor, string $calendarName): array {
        $events = [];

        $uid = (string) ($object['UID'][0] ?? '');
        $summary = (string) ($object['SUMMARY'][0] ?? '');
        $location = (string) ($object['LOCATION'][0] ?? '');

        // Skip private/confidential events
        $class = strtoupper((string) ($object['CLASS'][0] ?? 'PUBLIC'));
        if ($class === 'PRIVATE' || $class === 'CONFIDENTIAL') {
            return [];
        }

        // Handle DTSTART — can be a DateTime or an array of DateTimes for recurring events
        $dtStarts = $object['DTSTART'] ?? [];
        if (empty($dtStarts)) {
            return [];
        }

        // For non-recurring events, wrap in array
        if (!is_array($dtStarts) || $dtStarts instanceof \DateTimeInterface) {
            $dtStarts = [$dtStarts];
        }

        $dtEnds = $object['DTEND'] ?? [];
        if (!is_array($dtEnds) || $dtEnds instanceof \DateTimeInterface) {
            $dtEnds = [$dtEnds];
        }

        // The search result may return a single occurrence or multiple
        // For single events: DTSTART is [DateTime, params]
        // We need to handle both formats
        $start = null;
        $end = null;
        $isAllDay = false;

        if (isset($dtStarts[0]) && $dtStarts[0] instanceof \DateTimeInterface) {
            $start = $dtStarts[0];
            $isAllDay = (string) ($dtStarts[1]['VALUE'] ?? '') === 'DATE';
        } elseif (isset($dtStarts[0]) && is_string($dtStarts[0])) {
            try {
                $start = new \DateTimeImmutable($dtStarts[0]);
            } catch (\Exception $e) {
                return [];
            }
        }

        if ($start === null) {
            return [];
        }

        if (isset($dtEnds[0]) && $dtEnds[0] instanceof \DateTimeInterface) {
            $end = $dtEnds[0];
        } elseif (isset($dtEnds[0]) && is_string($dtEnds[0])) {
            try {
                $end = new \DateTimeImmutable($dtEnds[0]);
            } catch (\Exception $e) {
                // no end time
            }
        } elseif (isset($object['DURATION'][0])) {
            $end = \DateTimeImmutable::createFromInterface($start)->add(DateTimeParser::parseDuration($object['DURATION'][0]));
        }

        $event = [
            'uid' => $uid . '-' . $start->format('c'),
            'summary' => $summary,
            'location' => $location,
            'start' => $start->format('c'),
            'isAllDay' => $isAllDay,
            'calendarColor' => $calendarColor,
            'calendarName' => $calendarName,
        ];

        if ($end !== null) {
            $event['end'] = $end->format('c');
        }

        $events[] = $event;
        return $events;
    }
}
