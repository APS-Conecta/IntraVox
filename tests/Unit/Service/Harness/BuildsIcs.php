<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Harness;

/** A calendar fixture dated from the day the test runs. */
trait BuildsIcs {
    /** The ICS body of a published calendar holding one event three days out. */
    protected function ics(): string {
        $start = (new \DateTimeImmutable('now + 3 days'))->setTime(10, 0, 0);
        $stamp = fn (\DateTimeImmutable $d): string => $d->format('Ymd\THis\Z');
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//IntraVox tests//EN\r\n" .
            "BEGIN:VEVENT\r\nUID:own-origin-event-1@tests\r\nDTSTAMP:{$stamp(new \DateTimeImmutable('now'))}\r\n" .
            "DTSTART:{$stamp($start)}\r\nDTEND:{$stamp($start->modify('+1 hour'))}\r\n" .
            "SUMMARY:Jornada de vacunación de muestra\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }
}
