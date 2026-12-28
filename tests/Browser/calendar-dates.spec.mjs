// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The calendar block shows an all-day event on the date it has in the calendar, on any
// computer's clock, and an event with an hour on the person's own day (ticket IntraVox#235,
// spec IntraVox#34). The same calendar is read both ways a block can: as a calendar of the
// account, and by its public link. The browser's clock is the only one that counts: the
// server reads the range the block asks for. A day of the person ends at their own midnight,
// and their week on its Sunday (ticket IntraVox#240). Their month ends the same way, and an
// all-day event comes after the talks of the evening before it (ticket IntraVox#252). A block
// of five shows the nearest five events of a full calendar, whatever the order they were
// saved in (ticket IntraVox#251).

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, occ, writeSeedPage } from './support/instance.mjs'
import { calendarsOf } from './support/dav.mjs'
import { OWN_ORIGIN, publishCalendar } from './support/published-calendar.mjs'

/** The calendars' CalDAV uris, in the staff account. */
const CALENDAR = 'fechas-muestra'
const FULL_CALENDAR = 'agenda-llena-muestra'

/** The page holding both blocks, opened the way the app's own navigation opens a page. */
const PAGE = '/index.php/apps/intravox#calendar-dates-page'

/** Each block's title: the account's calendar, and the same one by its public link; then the block's range. */
const OWN_BLOCK = 'Agenda de muestra'
const LINK_BLOCK = 'Agenda publicada de muestra'
const FULL_OWN_BLOCK = 'Agenda llena de muestra'
const FULL_LINK_BLOCK = 'Agenda llena publicada de muestra'
const titleOf = (title, dateRange) => `${title}: ${dateRange}`

/** Fictional events of October 2027; the talk is at 21:30 of the 27th in Chile and at 13:30 of the 28th in Auckland. */
const EVENTS = [
	{ uid: 'fechas-1@seam', summary: 'Primer día del mes de muestra', start: '20271001', end: '20271002' },
	{ uid: 'fechas-2@seam', summary: 'Día 27 de muestra', start: '20271027', end: '20271028' },
	{ uid: 'fechas-3@seam', summary: 'Día 28 de muestra', start: '20271028', end: '20271029' },
	{ uid: 'fechas-4@seam', summary: 'Charla de muestra', start: new Date('2027-10-28T00:30:00Z') },
	{ uid: 'fechas-5@seam', summary: 'Último día del mes de muestra', start: '20271031', end: '20271101' },
]

/** The last day of September and the first of November, which a block of October never shows. */
const BESIDE_OCTOBER = [
	{ uid: 'fechas-6@seam', summary: 'Último día del mes anterior', start: '20270930', end: '20271001' },
	{ uid: 'fechas-7@seam', summary: 'Primer día del mes siguiente', start: '20271101', end: '20271102' },
]

/** Fictional events of November 2027, by the names the blocks show; the 21st is a Sunday, and the talks have hours of Chile. */
const NOVEMBER = [
	...[14, 15, 16, 17, 18, 21, 22].map((day) => ({ uid: `fechas-nov-${day}@seam`, summary: `Día ${day} de noviembre`, start: `202711${day}`, end: `202711${day + 1}` })),
	{ uid: 'fechas-terminada@seam', summary: 'Charla del 17 de 20:00 a 21:00', start: new Date('2027-11-17T23:00:00Z') },
	{ uid: 'fechas-en-curso@seam', summary: 'Charla del 17 de 21:30 a 22:30', start: new Date('2027-11-18T00:30:00Z') },
	{ uid: 'fechas-domingo@seam', summary: 'Charla del 21 de 22:30 a 23:30', start: new Date('2027-11-22T01:30:00Z') },
]

/** What the blocks show on each day, by the block's range. */
const LATER = ['Día 21 de noviembre', 'Charla del 21 de 22:30 a 23:30', 'Día 22 de noviembre']
const WEEK = ['Día 15 de noviembre', 'Día 16 de noviembre', 'Día 17 de noviembre', 'Charla del 17 de 20:00 a 21:00', 'Charla del 17 de 21:30 a 22:30', 'Día 18 de noviembre', 'Día 21 de noviembre', 'Charla del 21 de 22:30 a 23:30']
const MONTH = ['Primer día del mes de muestra', 'Día 27 de muestra', 'Charla de muestra', 'Día 28 de muestra', 'Último día del mes de muestra']
const EAST = ['Día 18 de noviembre', 'Charla del 17 de 20:00 a 21:00', 'Charla del 17 de 21:30 a 22:30', 'Día 21 de noviembre']
const DAYS = [
	{
		name: 'in Chile on a Wednesday at 22:00',
		timezoneId: 'America/Santiago',
		now: '2027-11-18T01:00:00Z',
		upcoming: ['Día 17 de noviembre', 'Charla del 17 de 21:30 a 22:30', 'Día 18 de noviembre', ...LATER],
		this_week: WEEK,
	},
	{ name: 'in Chile on a Sunday at 22:00', timezoneId: 'America/Santiago', now: '2027-11-22T01:00:00Z', upcoming: LATER, this_week: WEEK },
	{ name: 'in Chile on a Monday at 9:00', timezoneId: 'America/Santiago', now: '2027-11-15T12:00:00Z', upcoming: [...WEEK.slice(0, -1), ...LATER.slice(1)], this_week: WEEK },
	{
		name: 'east of UTC on a Wednesday at 8:00',
		timezoneId: 'Pacific/Auckland',
		now: '2027-11-16T19:00:00Z',
		// The talks are on the 18th and the 22nd there.
		upcoming: ['Día 17 de noviembre', ...EAST, 'Día 22 de noviembre', 'Charla del 21 de 22:30 a 23:30'],
		this_week: [...WEEK.slice(0, 3), ...EAST],
	},
	{ name: 'in Chile on the first day of a month, just after midnight', timezoneId: 'America/Santiago', now: '2027-10-01T03:05:00Z', this_month: MONTH },
	{ name: 'in Chile on the last day of a month at 22:00', timezoneId: 'America/Santiago', now: '2027-11-01T01:00:00Z', this_month: MONTH },
]

/** 60 fictional meetings, one every ten hours from 1 December 2027, saved from the last to the first. */
const FULL = Array.from({ length: 60 }, (_, i) => ({
	uid: `llena-${i + 1}@seam`,
	summary: `Reunión ${i + 1}`,
	start: new Date(Date.UTC(2027, 11, 1, 12 + 10 * i)),
})).reverse()

/** What the block shows of the all-day events on 27 October, wherever the person is: title, day, month, label and time. */
const ALL_DAY = [
	['Primer día del mes de muestra', '1', 'OCT.', '', 'Todo el día'],
	['Día 27 de muestra', '27', 'OCT.', 'Hoy', 'Todo el día'],
	['Día 28 de muestra', '28', 'OCT.', 'Mañana', 'Todo el día'],
	['Último día del mes de muestra', '31', 'OCT.', '', 'Todo el día'],
]

/** Moments of 27 October on the person's clock, the day, the label and the time the talk has there, and its place among the all-day events. */
const CLOCKS = [
	{ name: 'in Chile at noon', timezoneId: 'America/Santiago', now: '2027-10-27T15:00:00Z', talk: ['27', 'Hoy', /^(21|09):30/], place: 2 },
	{ name: 'in Chile in the evening, the 28th in UTC', timezoneId: 'America/Santiago', now: '2027-10-28T01:30:00Z', talk: ['27', 'Hoy', /^(21|09):30/], place: 2 },
	{ name: 'east of UTC in the morning, the 26th in UTC', timezoneId: 'Pacific/Auckland', now: '2027-10-26T19:00:00Z', talk: ['28', 'Mañana', /^(13|01):30/], place: 3 },
]

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	// A language serves nothing until it has a homepage (FolderContext::hasRealContent):
	// the baseline seed's «home» folder is the Spanish homepage.
	importSeed('sample-page')
	occ(['config:system:set', 'overwrite.cli.url', '--value', OWN_ORIGIN])
	const [own, link] = await seedCalendar(request, CALENDAR, 'Fechas de muestra', [...EVENTS, ...BESIDE_OCTOBER, ...NOVEMBER])
	const [fullOwn, fullLink] = await seedCalendar(request, FULL_CALENDAR, 'Agenda llena', FULL)
	const blocks = [
		...['this_month', 'upcoming', 'this_week'].flatMap((dateRange) => [
			{ title: titleOf(OWN_BLOCK, dateRange), dateRange, calendarIds: [own] },
			{ title: titleOf(LINK_BLOCK, dateRange), dateRange, externalIcsUrls: [link] },
		]),
		{ title: FULL_OWN_BLOCK, dateRange: 'upcoming', calendarIds: [fullOwn], limit: 5 },
		{ title: FULL_LINK_BLOCK, dateRange: 'upcoming', externalIcsUrls: [fullLink], limit: 5 },
	]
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

for (const { name, timezoneId, now, talk: [day, label, time], place } of CLOCKS) {
	test.describe(name, () => {
		test.use({ timezoneId })

		test('an all-day event keeps its date, and an event with an hour the person\u2019s day', async ({ page }) => {
			await page.clock.install({ time: new Date(now) })
			await login(page, accounts.staff, PAGE)

			for (const title of [OWN_BLOCK, LINK_BLOCK]) {
				const events = eventsOf(page, titleOf(title, 'this_month'))
				await expect.soft(events, title).toHaveCount(EVENTS.length)
				expect.soft(await events.evaluateAll(texts), title).toEqual(ALL_DAY.toSpliced(place, 0, ['Charla de muestra', day, 'OCT.', label, expect.stringMatching(time)]))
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

		test('today\u2019s events stay until the person\u2019s midnight, and the week and the month end at it', async ({ page }) => {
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

test.describe('a full calendar', () => {
	test.use({ timezoneId: 'America/Santiago' })

	test('a block of five shows its nearest five events', async ({ page }) => {
		await page.clock.install({ time: new Date('2027-12-01T11:00:00Z') })
		await login(page, accounts.staff, PAGE)

		for (const title of [FULL_OWN_BLOCK, FULL_LINK_BLOCK]) {
			await expect.soft(eventsOf(page, title).locator('.event-title'), title)
				.toHaveText(['Reunión 1', 'Reunión 2', 'Reunión 3', 'Reunión 4', 'Reunión 5'])
		}
	})
})

/** Saves $events in this order in the staff account's calendar $uri; answers the calendar's id for a block, and its public link. */
async function seedCalendar(request, uri, displayName, events) {
	const link = await publishCalendar(request, {
		owner: accounts.staff,
		calendar: `/remote.php/dav/calendars/${accounts.staff.uid}/${uri}/`,
		displayName,
		ownOrigin: OWN_ORIGIN,
		events,
	})
	const own = (await calendarsOf(request, accounts.staff)).find((calendar) => calendar.uri === uri)
	expect(own, 'the calendar is listed for the account').toBeDefined()
	return [own.id, link]
}

/** The events of the block titled $title. */
const eventsOf = (page, title) => page.locator('.calendar-widget')
	.filter({ has: page.getByRole('heading', { name: title, exact: true }) })
	.locator('.calendar-event')

/** The title, the day, the month, the label and the time each of $events shows. */
const texts = (events) => events.map((event) => ['title', 'date-day', 'date-month', 'proximity', 'time']
	.map((part) => event.querySelector(`.event-${part}`)?.textContent.trim() ?? ''))
