// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The seam's CalDAV fixtures: signing as an account the way a desktop client signs its
// requests, and the ICS timestamps and VEVENT text the specs write through DAV.

/** Authorization for CalDAV and OCS as $account, the way a desktop client signs its requests. */
export const basicAuth = (account) => `Basic ${Buffer.from(`${account.uid}:${account.password}`).toString('base64')}`

/** The headers of an OCS API request signed as $account. */
export const ocsHeaders = (account) => ({ Authorization: basicAuth(account), 'OCS-APIRequest': 'true' })

/** A UTC basic-format timestamp (YYYYMMDDTHHMMSSZ). */
export const stamp = (date) => date.toISOString().replace(/[-:]/g, '').replace(/\.\d{3}Z$/, 'Z')

/** A date $days out at $hour UTC: the day the code under test reads (now) is the fixture's source. */
export const daysOutAt = (days, hour) => {
	const date = new Date(Date.now() + days * 24 * 3600 * 1000)
	date.setUTCHours(hour, 0, 0, 0)
	return date
}

/** The MKCALENDAR body that creates a calendar named $displayName. */
export const mkcalendarBody = (displayName) =>
	'<c:mkcalendar xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:d="DAV:"><d:set><d:prop>'
	+ '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype>'
	+ `<d:displayname>${displayName}</d:displayname>`
	+ '</d:prop></d:set></c:mkcalendar>'

/** The ICS text of one VEVENT: $uid identifies it, $start and $summary are its own, it lasts an hour, and $location names its place when it has one. */
export const vevent = ({ uid, start, summary, location }) =>
	'BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//IntraVox seam//EN\r\nBEGIN:VEVENT\r\n'
	+ `UID:${uid}\r\nDTSTAMP:${stamp(new Date())}\r\n`
	+ `DTSTART:${stamp(start)}\r\nDTEND:${stamp(new Date(start.getTime() + 3600 * 1000))}\r\n`
	+ `SUMMARY:${summary}\r\n`
	+ (location ? `LOCATION:${location}\r\n` : '')
	+ 'END:VEVENT\r\nEND:VCALENDAR\r\n'
