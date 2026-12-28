// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The calendar block shows an all-day event on the date it has in the calendar, on any
// computer's clock, and an event with an hour on the person's own day (ticket IntraVox#235,
// spec IntraVox#34). The same calendar is read both ways a block can: as a calendar of the
// account, and by its public link. The browser's clock is the only one that counts: the
// server reads the range the block asks for. A day of the person ends at their own midnight,
// and their week on its Sunday (ticket IntraVox#240).

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, occ, writeSeedPage } from './support/instance.mjs'
import { calendarsOf } from './support/dav.mjs'
import { OWN_ORIGIN, publishCalendar } from './support/published-calendar.mjs'

/** The calendar's CalDAV uri, in the staff account. */
const CALENDAR = 'fechas-muestra'

/** The page holding both blocks, opened the way the app's own navigation opens a page. */
const PAGE = '/index.php/apps/intravox#calendar-dates-page'

/** Each block's title: the account's calendar, and the same one by its public link; then the block's range. */
const OWN_BLOCK = 'Agenda de muestra'
const LINK_BLOCK = 'Agenda publicada de muestra'
const titleOf = (title, dateRange) => `${title}: ${dateRange}`

/** Fictional events of October 2027; the last one is at 21:30 of the 27th in Chile and at 13:30 of the 28th in Auckland. */
const EVENTS = [
	{ uid: 'fechas-1@seam', summary: 'Primer día del mes de muestra', start: '20271001', end: '20271002' },
	{ uid: 'fechas-2@seam', summary: 'Día 27 de muestra', start: '20271027', end: '20271028' },
	{ uid: 'fechas-3@seam', summary: 'Día 28 de muestra', start: '20271028', end: '20271029' },
	{ uid: 'fechas-4@seam', summary: 'Charla de muestra', start: new Date('2027-10-28T00:30:00Z') },
]

/** Fictional events of November 2027, by the names the blocks show; the 21st is a Sunday, and the talks have hours of Chile. */
const NOVEMBER = [
	...[14, 15, 16, 17, 18, 21, 22].map((day) => ({ uid: `fechas-nov-${day}@seam`, summary: `Día ${day} de noviembre`, start: `202711${day}`, end: `202711${day + 1}` })),
	{ uid: 'fechas-terminada@seam', summary: 'Charla del 17 de 20:00 a 21:00', start: new Date('2027-11-17T23:00:00Z') },
	{ uid: 'fechas-en-curso@seam', summary: 'Charla del 17 de 21:30 a 22:30', start: new Date('2027-11-18T00:30:00Z') },
	{ uid: 'fechas-domingo@seam', summary: 'Charla del 21 de 22:30 a 23:30', start: new Date('2027-11-22T01:30:00Z') },
]

/** What the blocks show on days of November, by the block's range. */
const LATER = ['Día 21 de noviembre', 'Día 22 de noviembre', 'Charla del 21 de 22:30 a 23:30']
const WEEK = ['Día 15 de noviembre', 'Día 16 de noviembre', 'Día 17 de noviembre', 'Charla del 17 de 20:00 a 21:00', 'Día 18 de noviembre', 'Charla del 17 de 21:30 a 22:30', 'Día 21 de noviembre', 'Charla del 21 de 22:30 a 23:30']
const DAYS = [
	{
		name: 'in Chile on a Wednesday at 22:00',
		timezoneId: 'America/Santiago',
		now: '2027-11-18T01:00:00Z',
		upcoming: ['Día 17 de noviembre', 'Día 18 de noviembre', 'Charla del 17 de 21:30 a 22:30', ...LATER],
		this_week: WEEK,
	},
	{ name: 'in Chile on a Sunday at 22:00', timezoneId: 'America/Santiago', now: '2027-11-22T01:00:00Z', upcoming: LATER, this_week: WEEK },
	{ name: 'in Chile on a Monday at 9:00', timezoneId: 'America/Santiago', now: '2027-11-15T12:00:00Z', upcoming: [...WEEK.slice(0, -1), ...LATER.slice(1)], this_week: WEEK },
	{
		name: 'east of UTC on a Wednesday at 8:00',
		timezoneId: 'Pacific/Auckland',
		now: '2027-11-16T19:00:00Z',
		upcoming: [...WEEK.slice(2, -1), ...LATER.slice(1)],
		this_week: WEEK.slice(0, -1),
	},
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
		events: [...EVENTS, ...NOVEMBER],
	})
	const own = (await calendarsOf(request, accounts.staff)).find((calendar) => calendar.uri === CALENDAR)
	expect(own, 'the calendar is listed for the account').toBeDefined()
	const blocks = ['this_month', 'upcoming', 'this_week'].flatMap((dateRange) => [
		{ title: titleOf(OWN_BLOCK, dateRange), dateRange, calendarIds: [own.id] },
		{ title: titleOf(LINK_BLOCK, dateRange), dateRange, externalIcsUrls: [link] },
	])
	writeSeedPage('calendar-dates', {
		uniqueId: 'calendar-dates-page',
		title: 'Fechas de muestra',
		layout: {
			rows: [{
				id: 'row-1',
				columns: 1,
				widgets: blocks.map((block, i) => ({ id: `calendar-widget-${i + 1}`, type: 'calendar', column: 1, order: i + 1, limit: 20, ...block })),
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
				const events = eventsOf(page, titleOf(title, 'this_month'))
				await expect.soft(events, title).toHaveCount(EVENTS.length)
				expect.soft(await events.evaluateAll(texts), title).toEqual([...ALL_DAY, ['Charla de muestra', day, 'OCT.', label, expect.stringMatching(time)]])
			}

			// An event of the account's calendar opens Calendario on the day its badge shows.
			for (const [summary, date] of [['Día 27 de muestra', '27'], ['Charla de muestra', day]]) {
				await expect.soft(eventsOf(page, titleOf(OWN_BLOCK, 'this_month')).filter({ hasText: summary }), summary)
					.toHaveAttribute('href', new RegExp(`/apps/calendar/timeGridDay/2027-10-${date}$`))
			}
		})
	})
}

for (const { name, timezoneId, now, ...shown } of DAYS) {
	test.describe(name, () => {
		test.use({ timezoneId })

		test('today\u2019s events stay until the person\u2019s midnight, and the week ends on its Sunday', async ({ page }) => {
			await page.clock.install({ time: new Date(now) })
			await login(page, accounts.staff, PAGE)

			for (const [dateRange, summaries] of Object.entries(shown)) {
				for (const title of [titleOf(OWN_BLOCK, dateRange), titleOf(LINK_BLOCK, dateRange)]) {
					await expect.soft(eventsOf(page, title).locator('.event-title'), title).toHaveText(summaries)
				}
			}
		})
	})
}

/** The events of the block titled $title. */
const eventsOf = (page, title) => page.locator('.calendar-widget')
	.filter({ has: page.getByRole('heading', { name: title, exact: true }) })
	.locator('.calendar-event')

/** The title, the day, the month, the label and the time each of $events shows. */
const texts = (events) => events.map((event) => ['title', 'date-day', 'date-month', 'proximity', 'time']
	.map((part) => event.querySelector(`.event-${part}`)?.textContent.trim() ?? ''))
