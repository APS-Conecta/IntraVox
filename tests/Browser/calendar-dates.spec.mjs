// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The calendar block shows an all-day event on the date it has in the calendar, on any
// computer's clock, and an event with an hour on the person's own day (ticket IntraVox#235,
// spec IntraVox#34). The same calendar is read both ways a block can: as a calendar of the
// account, and by its public link. The browser's clock is the only one that counts: the
// server reads the range the block asks for.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, occ, writeSeedPage } from './support/instance.mjs'
import { calendarsOf } from './support/dav.mjs'
import { OWN_ORIGIN, publishCalendar } from './support/published-calendar.mjs'

/** The calendar's CalDAV uri, in the staff account. */
const CALENDAR = 'fechas-muestra'

/** The page holding both blocks, opened the way the app's own navigation opens a page. */
const PAGE = '/index.php/apps/intravox#calendar-dates-page'

/** Each block's title: the account's calendar, and the same one by its public link. */
const OWN_BLOCK = 'Agenda de muestra'
const LINK_BLOCK = 'Agenda publicada de muestra'

/** Fictional events of October 2027; the last one is at 21:30 of the 27th in Chile and at 13:30 of the 28th in Auckland. */
const EVENTS = [
	{ uid: 'fechas-1@seam', summary: 'Primer día del mes de muestra', start: '20271001', end: '20271002' },
	{ uid: 'fechas-2@seam', summary: 'Día 27 de muestra', start: '20271027', end: '20271028' },
	{ uid: 'fechas-3@seam', summary: 'Día 28 de muestra', start: '20271028', end: '20271029' },
	{ uid: 'fechas-4@seam', summary: 'Charla de muestra', start: new Date('2027-10-28T00:30:00Z') },
]

/** What the block shows of the all-day events on 27 October, wherever the person is: title, day, month, label and time. */
const ALL_DAY = [
	['Primer día del mes de muestra', '1', 'OCT.', '', 'Todo el día'],
	['Día 27 de muestra', '27', 'OCT.', 'Hoy', 'Todo el día'],
	['Día 28 de muestra', '28', 'OCT.', 'Mañana', 'Todo el día'],
]

/** Moments of 27 October on the person's clock, and the day, the label and the time the talk has there. */
const CLOCKS = [
	{ name: 'in Chile at noon', timezoneId: 'America/Santiago', now: '2027-10-27T15:00:00Z', talk: ['27', 'Hoy', /^(21|09):30/] },
	{ name: 'in Chile in the evening, the 28th in UTC', timezoneId: 'America/Santiago', now: '2027-10-28T01:30:00Z', talk: ['27', 'Hoy', /^(21|09):30/] },
	{ name: 'east of UTC in the morning, the 26th in UTC', timezoneId: 'Pacific/Auckland', now: '2027-10-26T19:00:00Z', talk: ['28', 'Mañana', /^(13|01):30/] },
]

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	// A language serves nothing until it has a homepage (FolderContext::hasRealContent):
	// the baseline seed's «home» folder is the Spanish homepage.
	importSeed('sample-page')
	occ(['config:system:set', 'overwrite.cli.url', '--value', OWN_ORIGIN])
	const link = await publishCalendar(request, {
		owner: accounts.staff,
		calendar: `/remote.php/dav/calendars/${accounts.staff.uid}/${CALENDAR}/`,
		displayName: 'Fechas de muestra',
		ownOrigin: OWN_ORIGIN,
		events: EVENTS,
	})
	const own = (await calendarsOf(request, accounts.staff)).find((calendar) => calendar.uri === CALENDAR)
	expect(own, 'the calendar is listed for the account').toBeDefined()
	const block = (order, title, source) => ({ id: `calendar-widget-${order}`, type: 'calendar', column: 1, order, title, dateRange: 'this_month', limit: 10, ...source })
	writeSeedPage('calendar-dates', {
		uniqueId: 'calendar-dates-page',
		title: 'Fechas de muestra',
		layout: {
			rows: [{
				id: 'row-1',
				columns: 1,
				widgets: [block(1, OWN_BLOCK, { calendarIds: [own.id] }), block(2, LINK_BLOCK, { externalIcsUrls: [link] })],
			}],
		},
	})
	importSeed('calendar-dates')
})

for (const { name, timezoneId, now, talk: [day, label, time] } of CLOCKS) {
	test.describe(name, () => {
		test.use({ timezoneId })

		test('an all-day event keeps its date, and an event with an hour the person\u2019s day', async ({ page }) => {
			await page.clock.install({ time: new Date(now) })
			await login(page, accounts.staff, PAGE)

			for (const title of [OWN_BLOCK, LINK_BLOCK]) {
				const events = page.locator('.calendar-widget')
					.filter({ has: page.getByRole('heading', { name: title, exact: true }) })
					.locator('.calendar-event')
				await expect.soft(events, title).toHaveCount(EVENTS.length)
				expect.soft(await events.evaluateAll(texts), title).toEqual([...ALL_DAY, ['Charla de muestra', day, 'OCT.', label, expect.stringMatching(time)]])
			}

			// An event of the account's calendar opens Calendario on the day its badge shows.
			for (const [summary, date] of [['Día 27 de muestra', '27'], ['Charla de muestra', day]]) {
				await expect.soft(page.getByRole('link').filter({ hasText: summary }).and(page.locator('[href*="/apps/calendar/"]')), summary)
					.toHaveAttribute('href', new RegExp(`/apps/calendar/timeGridDay/2027-10-${date}$`))
			}
		})
	})
}

/** The title, the day, the month, the label and the time each of $events shows. */
const texts = (events) => events.map((event) => ['title', 'date-day', 'date-month', 'proximity', 'time']
	.map((part) => event.querySelector(`.event-${part}`)?.textContent.trim() ?? ''))
