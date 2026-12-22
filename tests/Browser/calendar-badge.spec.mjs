// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The calendar block's date badge meets WCAG 2.1 AA on any calendar colour (ticket
// IntraVox#65, spec IntraVox#34, «Screen readers and keyboards»): the badge's background is
// the calendar's colour, so its text colour must follow that background's luminance, not one
// fixed colour. The check drives the two ends the rule must cover — Nextcloud's default
// calendar blue (#0082c9, dark) and a light yellow (#f5d90a) — each as the staff account's
// own calendar with one event tomorrow, and holds the block to the axe gate, color-contrast
// included. Two more calendars carry the 3- and 8-digit hex forms the colour sanitizer
// passes, so the pick covers every form a calendar colour can take. The events are tomorrow
// so the «Mañana» proximity label (calendar-coloured text on the card's own background) is
// on the page the gate reads too. The Primary background gets its own block (ticket
// IntraVox#69): its event carries the time and the location the dark look draws, and the
// same gate holds them to AA.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, writeSeedPage } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { basicAuth, daysOutAt, mkcalendarBody, vevent } from './support/dav.mjs'

/** The staff account's calendars, as CalDAV addresses them. */
const CALENDAR_HOME = `/remote.php/dav/calendars/${accounts.staff.uid}/`

/**
 * Each fixture calendar: its CalDAV uri and display name, its colour (the two ends the
 * luminance rule must cover, then the 3- and 8-digit hex forms), and the event it holds —
 * fictional, and tomorrow (the date the code reads: now), so the block's upcoming range
 * holds it and the proximity label renders.
 */
const CALENDARS = [
	{
		uri: 'badge-azul-muestra',
		displayName: 'Calendario azul de muestra',
		color: '#0082c9',
		computedColor: 'rgb(0, 130, 201)',
		event: { uid: 'badge-azul-1@seam', summary: 'Reunión de muestra', start: daysOutAt(1, 10) },
	},
	{
		uri: 'badge-claro-muestra',
		displayName: 'Calendario claro de muestra',
		color: '#f5d90a',
		computedColor: 'rgb(245, 217, 10)',
		event: { uid: 'badge-claro-1@seam', summary: 'Capacitación de muestra', start: daysOutAt(1, 15) },
	},
	{
		uri: 'badge-corto-muestra',
		displayName: 'Calendario corto de muestra',
		color: '#abc',
		computedColor: 'rgb(170, 187, 204)',
		event: { uid: 'badge-corto-1@seam', summary: 'Ronda de muestra', start: daysOutAt(1, 12) },
	},
	{
		uri: 'badge-alfa-muestra',
		displayName: 'Calendario alfa de muestra',
		color: '#0082c9ff',
		computedColor: 'rgb(0, 130, 201)',
		event: { uid: 'badge-alfa-1@seam', summary: 'Turno de muestra', start: daysOutAt(1, 9) },
	},
]

/**
 * The calendar the Primary-background block reads: its event carries the time and the
 * location that background's dark look draws, and its calendar is its own so the event
 * renders once, in that block alone.
 */
const PRIMARY = {
	uri: 'badge-primario-muestra',
	displayName: 'Calendario primario de muestra',
	color: '#0082c9',
	event: {
		uid: 'badge-primario-1@seam',
		summary: 'Cena de muestra',
		location: 'Sala Farol de muestra',
		start: daysOutAt(1, 19),
	},
}

/** The page holding the calendar block, opened the way the app's own navigation opens a page. */
const PAGE = '/index.php/apps/intravox#calendar-badge-page'

/** The app's own calendars endpoint, the surface the widget editor reads. */
const CALENDARS_API = '/index.php/apps/intravox/api/calendar/calendars'

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	// A language serves nothing until it has a homepage (FolderContext::hasRealContent):
	// the baseline seed's «home» folder is the Spanish homepage.
	importSeed('sample-page')
	for (const calendar of [...CALENDARS, PRIMARY]) {
		await createCalendar(request, calendar)
	}
	// The calendar ids the page seed needs are the ones the app's own endpoint answers;
	// the colour each answers is the DAV property the fixture wrote.
	const calendars = await fetchCalendars(request)
	const ids = CALENDARS.map((calendar) => {
		const found = calendars.find((c) => c.uri === calendar.uri)
		expect(found, `the calendar ${calendar.uri} is listed for the account`).toBeDefined()
		expect(found.color, `the calendar ${calendar.uri} carries the colour the fixture wrote`).toBe(calendar.color)
		return found.id
	})
	const primary = calendars.find((c) => c.uri === PRIMARY.uri)
	expect(primary, `the calendar ${PRIMARY.uri} is listed for the account`).toBeDefined()
	writeSeedPage('calendar-badge', {
		uniqueId: 'calendar-badge-page',
		title: 'Próximas actividades',
		layout: {
			rows: [{
				id: 'row-1',
				columns: 1,
				widgets: [{
					id: 'calendar-widget-1',
					type: 'calendar',
					column: 1,
					order: 1,
					title: 'Próximas actividades',
					calendarIds: ids,
					dateRange: 'upcoming',
					limit: 5,
				}],
			}, {
				id: 'row-2',
				columns: 1,
				widgets: [{
					id: 'calendar-widget-2',
					type: 'calendar',
					column: 1,
					order: 1,
					title: 'Agenda de muestra',
					calendarIds: [primary.id],
					dateRange: 'upcoming',
					limit: 5,
					showTime: true,
					showLocation: true,
					backgroundColor: 'var(--color-primary-element)',
				}],
			}],
		},
	})
	importSeed('calendar-badge')
})

test('the calendar block\u2019s badge meets WCAG 2.1 AA on a dark and a light calendar colour', async ({ page }) => {
	await login(page, accounts.staff, PAGE)

	for (const calendar of CALENDARS) {
		// The block loads on its own after the page renders; the event's title is the state
		// everything else hangs from, so waiting for it waits for the load.
		const event = page.locator('.calendar-event').filter({ hasText: calendar.event.summary })
		await expect(event.locator('.event-title')).toHaveText(calendar.event.summary)
		await expect(event.locator('.event-date-day')).toHaveText(String(calendar.event.start.getDate()))
		// The badge carries the calendar's colour, so the gate that follows reads the
		// fixture colours, not one colour twice.
		await expect(event.locator('.event-date-badge')).toHaveCSS('background-color', calendar.computedColor)
		// Tomorrow's label is on the page: the calendar-coloured text the gate reads too.
		await expect(event.locator('.event-proximity')).toHaveText('Mañana')
	}

	await expectWcag21Aa(page)
})

test('the calendar block\u2019s event time and location meet WCAG 2.1 AA on the Primary background', async ({ page }) => {
	await login(page, accounts.staff, PAGE)

	// The Primary background is the dark look (has-dark-background is its marker); its
	// block renders the fixture's event once, with the time and the location the gate reads.
	const event = page.locator('.calendar-widget.has-dark-background .calendar-event')
	await expect(event.locator('.event-title')).toHaveText(PRIMARY.event.summary)
	await expect(event.locator('.event-time')).toHaveText(/\d{1,2}:\d{2}/)
	await expect(event.locator('.event-location')).toHaveText(PRIMARY.event.location)

	await expectWcag21Aa(page)
})

/**
 * Creates the calendar (idempotent: a re-run of the check reuses it), colours it through
 * the DAV property the server maps to the calendar's colour, and puts one event in it.
 */
async function createCalendar(request, calendar) {
	const auth = basicAuth(accounts.staff)
	const url = `${CALENDAR_HOME}${calendar.uri}/`
	// MKCALENDAR answers 405 when the calendar already exists; either way the calendar is there.
	await request.fetch(url, {
		method: 'MKCALENDAR',
		headers: { Authorization: auth, 'Content-Type': 'application/xml' },
		data: mkcalendarBody(calendar.displayName),
	})
	// The apple calendar-color property is the one the server's CalDAV backend stores.
	const proppatch = await request.fetch(url, {
		method: 'PROPPATCH',
		headers: { Authorization: auth, 'Content-Type': 'application/xml' },
		data: '<d:propertyupdate xmlns:d="DAV:" xmlns:a="http://apple.com/ns/ical/">'
			+ `<d:set><d:prop><a:calendar-color>${calendar.color}</a:calendar-color></d:prop></d:set></d:propertyupdate>`,
	})
	expect(proppatch.status(), `the calendar ${calendar.uri} took its colour`).toBeLessThan(300)

	const put = await request.fetch(`${url}${calendar.uri}.ics`, {
		method: 'PUT',
		headers: { Authorization: auth, 'Content-Type': 'text/calendar' },
		data: vevent(calendar.event),
	})
	expect(put.status(), `the event was written to the calendar ${calendar.uri}`).toBeLessThan(300)
}

/** The account's calendars, as the app's own endpoint answers them. */
async function fetchCalendars(request) {
	const response = await request.get(CALENDARS_API, { headers: { Authorization: basicAuth(accounts.staff) } })
	expect(response.ok(), 'the calendars endpoint answered').toBeTruthy()
	return (await response.json()).calendars
}
