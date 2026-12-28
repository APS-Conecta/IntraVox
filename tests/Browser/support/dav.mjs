// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The seam's CalDAV and OCS fixtures: signing as an account the way a desktop client signs
// its requests, the public share of the intranet, and the ICS timestamps and VEVENT text the
// specs write through DAV.

import { expect } from '@playwright/test'
import { ADMIN } from './accounts.mjs'
import { BASE } from './instance.mjs'

/** Authorization for CalDAV and OCS as $account, the way a desktop client signs its requests. */
export const basicAuth = (account) => `Basic ${Buffer.from(`${account.uid}:${account.password}`).toString('base64')}`

/** The headers of an OCS API request signed as $account. */
export const ocsHeaders = (account) => ({ Authorization: basicAuth(account), 'OCS-APIRequest': 'true' })

/** The notifications $account holds, read through the OCS API once the request or command that causes them has answered. */
export async function notificationsOf(request, account) {
	const response = await request.get(`${BASE}/ocs/v2.php/apps/notifications/api/v2/notifications?format=json`, { headers: ocsHeaders(account) })
	expect(response.status()).toBe(200)
	return (await response.json()).ocs.data
}

/** Dismisses $notification of $account, as the bell's ✕ does. */
export async function dismissNotification(request, account, notification) {
	const response = await request.delete(`${BASE}/ocs/v2.php/apps/notifications/api/v2/notifications/${notification.notification_id}`, { headers: ocsHeaders(account) })
	expect(response.status()).toBe(200)
}

/** The public link of the Spanish language folder, made through the OCS share API as admin. */
export async function createLanguageShare(request) {
	const response = await request.post(`${BASE}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`, {
		headers: ocsHeaders(ADMIN),
		form: { path: '/IntraVox/es', shareType: 3, permissions: 1 },
	})
	expect(response.ok()).toBe(true)
	return (await response.json()).ocs.data.token
}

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

/** The calendars of $account, as the app's own endpoint answers them, the surface the widget editor reads. */
export async function calendarsOf(request, account) {
	const response = await request.get('/index.php/apps/intravox/api/calendar/calendars', { headers: { Authorization: basicAuth(account) } })
	expect(response.ok(), 'the calendars endpoint answered').toBeTruthy()
	return (await response.json()).calendars
}

/** The titles of the items Calendario's dashboard widget gives $account: what is in its calendars and its subscriptions. */
export async function calendarWidgetTitles(request, account) {
	const response = await request.get(`${BASE}/ocs/v2.php/apps/dashboard/api/v2/widget-items?widgets[]=calendar&format=json`, { headers: ocsHeaders(account) })
	expect(response.ok(), 'the dashboard widget-items endpoint answered').toBeTruthy()
	const items = (await response.json())?.ocs?.data?.calendar?.items
	expect(items, 'the Calendar dashboard widget is registered').toBeDefined()
	return items.map((item) => item.title)
}

/** A date's value in ICS: a moment, or a whole day when $at is its YYYYMMDD. */
const icsDate = (at) => (typeof at === 'string' ? `;VALUE=DATE:${at}` : `:${stamp(at)}`)

/** The ICS text of one VEVENT: $uid identifies it, $start and $summary are its own, it lasts an hour unless it has its own $end, an all-day one gives both as YYYYMMDD, and $location names its place when it has one. */
export const vevent = ({ uid, start, end = new Date(start.getTime() + 3600 * 1000), summary, location }) =>
	'BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//IntraVox seam//EN\r\nBEGIN:VEVENT\r\n'
	+ `UID:${uid}\r\nDTSTAMP:${stamp(new Date())}\r\n`
	+ `DTSTART${icsDate(start)}\r\nDTEND${icsDate(end)}\r\n`
	+ `SUMMARY:${summary}\r\n`
	+ (location ? `LOCATION:${location}\r\n` : '')
	+ 'END:VEVENT\r\nEND:VCALENDAR\r\n'
