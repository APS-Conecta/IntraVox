// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A calendar published read-only through CalDAV, as the specs that read its public link make it.

import { expect } from '@playwright/test'
import { basicAuth, mkcalendarBody, vevent } from './dav.mjs'

/** The instance's own origin: the address the container reaches itself at, `overwrite.cli.url`'s value. */
export const OWN_ORIGIN = 'http://localhost'

/**
 * Creates the calendar (idempotent: a re-run of the check reuses it), puts $events in it,
 * publishes it read-only and answers the public link the DAV server returns.
 * $ownOrigin is the address the instance reaches itself at, so the link is one it can fetch.
 */
export async function publishCalendar(request, { owner, calendar, displayName, ownOrigin, events }) {
	const auth = basicAuth(owner)
	// MKCALENDAR answers 405 when the calendar already exists; either way the calendar is there.
	await request.fetch(calendar, {
		method: 'MKCALENDAR',
		headers: { Authorization: auth, 'Content-Type': 'application/xml' },
		data: mkcalendarBody(displayName),
	})

	for (const event of events) {
		const put = await request.fetch(`${calendar}${event.uid}.ics`, {
			method: 'PUT',
			headers: { Authorization: auth, 'Content-Type': 'text/calendar' },
			data: vevent(event),
		})
		expect(put.status(), 'the event was written to the published calendar').toBeLessThan(300)
	}

	// The publish link the DAV server answers: requested with the instance's own origin as
	// the Host, so the link is the address the server itself can fetch.
	let link = await publishedLink(request, auth, calendar, ownOrigin)
	if (!link) {
		const publish = await request.fetch(calendar, {
			method: 'POST',
			headers: { Authorization: auth, 'Content-Type': 'application/xml' },
			data: '<x1:publish-calendar xmlns:x1="http://calendarserver.org/ns/"/>',
		})
		expect(publish.status(), 'the calendar was published read-only').toBe(202)
		link = await publishedLink(request, auth, calendar, ownOrigin)
	}
	expect(link, 'the calendar\u2019s public read-only link was answered').toBeTruthy()
	return `${link}/?export`
}

/** The calendar's public link, or null while it is unpublished. */
async function publishedLink(request, auth, calendar, ownOrigin) {
	const propfind = await request.fetch(calendar, {
		method: 'PROPFIND',
		headers: {
			Authorization: auth,
			'Content-Type': 'application/xml',
			Depth: '0',
			Host: new URL(ownOrigin).host,
		},
		data: '<d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/">'
			+ '<d:prop><cs:publish-url/></d:prop></d:propfind>',
	})
	const href = (await propfind.text()).match(/<d:href>([^<]*public-calendars\/[^<]+)<\/d:href>/)
	return href ? decodeURIComponent(href[1]) : null
}
