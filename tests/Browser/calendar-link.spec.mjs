// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The calendar block reads a calendar published by the same instance (ticket IntraVox#52, spec
// IntraVox#34, Q58 «Efemérides de salud»): the jefatura account publishes a calendar read-only
// through CalDAV, and a calendar block on a page reads that public link, so the viewer never has
// the calendar in Calendario. The link points at the instance itself — http://localhost here,
// the address the throwaway instance reaches itself at and the value written to
// `overwrite.cli.url`, which the code under test reads as the instance's own origin — so the
// outbound URL check would refuse it as a local address without the own-origin rule.
//
// The seed is written at run time (the publish link's token is per-instance) under the seam's
// seed tree and imported through the managed path like the static seeds; the page opens by its
// hash deep link, the form the app's own navigation uses. The Calendar app, which registers the
// dashboard widget the last check reads, is not in the seam's image and is installed here only.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, occ } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { mkdirSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))

/** The instance's own origin: the address the container reaches itself at, `overwrite.cli.url`'s value. */
const OWN_ORIGIN = 'http://localhost'

/** The jefatura account's published calendar, as CalDAV addresses it. */
const CALENDAR = '/remote.php/dav/calendars/sample-jefatura/efemerides-muestra/'

/** The event the block must show: fictional, and in the next days so the block's upcoming range holds it. */
const EVENT_SUMMARY = 'Jornada de vacunación de muestra'

/** The event's start: three days out, so the date the code reads (now) is the fixture's source. */
const EVENT_START = new Date(Date.now() + 3 * 24 * 3600 * 1000)
EVENT_START.setUTCHours(10, 0, 0, 0)

/** The page holding the calendar block, opened the way the app's own navigation opens a page. */
const PAGE = '/index.php/apps/intravox#calendar-link-page'

/** The dashboard widget-items endpoint of the Calendar widget, the surface a viewer's own calendars feed. */
const WIDGET_ITEMS = '/ocs/v2.php/apps/dashboard/api/v2/widget-items?widgets[]=calendar'

/** Authorization for CalDAV and OCS as an account, the way a desktop client signs its requests. */
const basicAuth = (account) => `Basic ${Buffer.from(`${account.uid}:${account.password}`).toString('base64')}`

/** A UTC basic-format timestamp (YYYYMMDDTHHMMSSZ). */
const stamp = (date) => date.toISOString().replace(/[-:]/g, '').replace(/\.\d{3}Z$/, 'Z')

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	// A language serves nothing until it has a homepage (FolderContext::hasRealContent):
	// the baseline seed's «home» folder is the Spanish homepage.
	importSeed('sample-page')
	// The Calendar app registers the Calendar dashboard widget the last check reads; the
	// Dashboard app it answers through ships disabled.
	try {
		occ(['app:enable', 'calendar'])
	} catch {
		occ(['app:install', 'calendar'])
	}
	occ(['app:enable', 'dashboard'])
	// The instance's own origin, the address the code under test reads through IConfig.
	occ(['config:system:set', 'overwrite.cli.url', '--value', OWN_ORIGIN])

	const link = await publishCalendar(request)
	writeSeed(link)
	importSeed('calendar-link')
})

test('the calendar block shows the instance\u2019s own published calendar to an account that does not have it', async ({ page, request }) => {
	await login(page, accounts.staff, PAGE)

	// The block loads on its own after the page renders; the event's title is the state
	// everything else hangs from, so waiting for it waits for the load.
	const event = page.locator('.calendar-event').filter({ hasText: EVENT_SUMMARY })
	await expect(event.locator('.event-title')).toHaveText(EVENT_SUMMARY)
	await expect(event.locator('.event-date-day')).toHaveText(String(new Date(EVENT_START.toISOString()).getDate()))

	// The viewer's Calendar dashboard widget does not list the event: the account has no
	// calendar holding it. The owner's does, so the check is not vacuous.
	const viewerTitles = await widgetItemTitles(page.request)
	expect(viewerTitles, 'the viewer\u2019s Calendar dashboard widget lists no event of a calendar it does not have').not.toContain(EVENT_SUMMARY)
	const ownerTitles = await widgetItemTitles(request, { Authorization: basicAuth(accounts.jefatura) })
	expect(ownerTitles, 'the owner\u2019s Calendar dashboard widget lists the published event').toContain(EVENT_SUMMARY)

	await expectWcag21Aa(page)
})

/** The Calendar dashboard widget's item titles, as $context's account sees them. */
async function widgetItemTitles(context, headers = {}) {
	const response = await context.get(WIDGET_ITEMS, {
		headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', ...headers },
	})
	expect(response.ok(), 'the dashboard widget-items endpoint answered').toBeTruthy()
	const items = (await response.json())?.ocs?.data?.calendar?.items
	expect(items, 'the Calendar dashboard widget is registered').toBeDefined()
	return items.map((item) => item.title)
}

/**
 * Creates the calendar (idempotent: a re-run of the check reuses it), puts one event in the
 * next days, publishes it read-only and answers the public link the DAV server returns.
 */
async function publishCalendar(request) {
	const auth = basicAuth(accounts.jefatura)
	// MKCALENDAR answers 405 when the calendar already exists; either way the calendar is there.
	await request.fetch(CALENDAR, {
		method: 'MKCALENDAR',
		headers: { Authorization: auth, 'Content-Type': 'application/xml' },
		data: '<c:mkcalendar xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:d="DAV:"><d:set><d:prop>'
			+ '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype>'
			+ '<d:displayname>Efemérides de salud de muestra</d:displayname>'
			+ '</d:prop></d:set></c:mkcalendar>',
	})

	const event = 'BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//IntraVox seam//EN\r\nBEGIN:VEVENT\r\n'
		+ `UID:efemerides-muestra-1@seam\r\nDTSTAMP:${stamp(new Date())}\r\n`
		+ `DTSTART:${stamp(EVENT_START)}\r\nDTEND:${stamp(new Date(EVENT_START.getTime() + 3600 * 1000))}\r\n`
		+ `SUMMARY:${EVENT_SUMMARY}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n`
	const put = await request.fetch(`${CALENDAR}efemerides.ics`, {
		method: 'PUT',
		headers: { Authorization: auth, 'Content-Type': 'text/calendar' },
		data: event,
	})
	expect(put.status(), 'the event was written to the published calendar').toBeLessThan(300)

	// The publish link the DAV server answers: requested with the instance's own origin as
	// the Host, so the link is the address the server itself can fetch.
	let link = await publishedLink(request, auth)
	if (!link) {
		const publish = await request.fetch(CALENDAR, {
			method: 'POST',
			headers: { Authorization: auth, 'Content-Type': 'application/xml' },
			data: '<x1:publish-calendar xmlns:x1="http://calendarserver.org/ns/"/>',
		})
		expect(publish.status(), 'the calendar was published read-only').toBe(202)
		link = await publishedLink(request, auth)
	}
	expect(link, 'the calendar\u2019s public read-only link was answered').toBeTruthy()
	return `${link}/?export`
}

/** The calendar's public link, or null while it is unpublished. */
async function publishedLink(request, auth) {
	const propfind = await request.fetch(CALENDAR, {
		method: 'PROPFIND',
		headers: {
			Authorization: auth,
			'Content-Type': 'application/xml',
			Depth: '0',
			Host: new URL(OWN_ORIGIN).host,
		},
		data: '<d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/">'
			+ '<d:prop><cs:publish-url/></d:prop></d:propfind>',
	})
	const href = (await propfind.text()).match(/<d:href>([^<]*public-calendars\/[^<]+)<\/d:href>/)
	return href ? decodeURIComponent(href[1]) : null
}

/** Writes the page seed holding the calendar block that reads $link, under the seam's seed tree. */
function writeSeed(link) {
	const pageJson = join(here, 'support/seeds/calendar-link/calendar-link-page/calendar-link-page.json')
	mkdirSync(dirname(pageJson), { recursive: true })
	writeFileSync(pageJson, JSON.stringify({
		uniqueId: 'calendar-link-page',
		title: 'Efemérides de salud',
		layout: {
			rows: [{
				id: 'row-1',
				columns: 1,
				widgets: [{
					id: 'calendar-widget-1',
					type: 'calendar',
					column: 1,
					order: 1,
					title: 'Efemérides de salud',
					externalIcsUrls: [link],
					dateRange: 'upcoming',
					limit: 5,
				}],
			}],
		},
	}, null, 2) + '\n')
}
