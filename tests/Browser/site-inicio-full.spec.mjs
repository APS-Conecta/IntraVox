// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The full «Inicio» (ticket APS-Conecta/IntraVox#53, spec APS-Conecta/IntraVox#34 «Inicio»): the
// accesos of the installed apps, «Tu día» and «Del establecimiento», from the facts' apps and
// Efemérides link. The APS apps are not in the instance: fixture apps register their widget ids
// (support/apps), «Metas sanitarias» in one of its own, installed only once the page is there.
// Calendar and Talk come from the app store. Afterwards the sample «Inicio» is written again and
// what this spec installed, its calendar and its links page are removed.

import { readFileSync, rmSync, writeFileSync } from 'node:fs'
import { test, expect, request as requests } from '@playwright/test'
import { accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { createAviso, deleteAsAdmin, modifiedAt, PAGES_API } from './support/avisos.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { basicAuth, calendarsOf, calendarWidgetTitles, createLanguageShare, daysOutAt, ocsHeaders, vevent } from './support/dav.mjs'
import { leaveEditMode, savePage } from './support/edit-mode.mjs'
import { requestToken } from './support/favorites.mjs'
import { FACTS, INICIO_API, readInicio, restoreInicio } from './support/inicio.mjs'
import { BASE, enableStoreApp, importSeed, installFixtureApp, occ, removeFixtureApp, SEAM, writeSeedPage } from './support/instance.mjs'
import { expectAvisoTeam } from './support/news.mjs'
import { hold, watchApi } from './support/requests.mjs'
import { publishCalendar } from './support/published-calendar.mjs'

/** The instance's own origin: the address the container reaches itself at. */
const OWN_ORIGIN = 'http://localhost'
const SEED = new URL('./support/seeds/site-inicio-full/', import.meta.url)
const FULL = `${SEAM}/support/seeds/site-inicio-full/facts-efemerides.json`
/** «Tu día» with one block alone, «Mis días». */
const MY_DAY = `${SEAM}/support/seeds/site-inicio-full/facts-my-day.json`

const INICIO = '/index.php/apps/intravox/#page-inicio'
/** Health days to come, soonest first: as many as «Mis próximas reuniones» has places. */
const DAYS = ['Día mundial de muestra 1', 'Día mundial de muestra 2', 'Día mundial de muestra 3']
/** Under way since before today, the first to begin first: as many as the block has places. */
const MONTHS = ['Mes de muestra 1', 'Mes de muestra 2', 'Mes de muestra 3', 'Mes de muestra 4']
const CALENDAR = '/remote.php/dav/calendars/sample-jefatura/efemerides-inicio/'
const CALENDAR_NAME = 'Efemérides Salud de muestra'
/** What «Efemérides de salud» shows: the days to come first, and the first month under way in the place left. */
const SHOWN_DAYS = [...DAYS, MONTHS[0]]
const STORE_APPS = ['calendar', 'spreed']

/** The accesos the full facts give, by group. */
const GROUPS = {
	'Día a día': ['Archivos', 'Calendario', 'Talk', 'Contactos'],
	'Clínica y gestión': ['Farmacia', 'Epidemiología', 'Estadística', 'Territorio'],
	Personal: ['Recursos Humanos', 'IA'],
}

/** Every heading of the content under the full facts, «Metas sanitarias» apart, column by column. */
const HEADINGS = [
	'Tu día', 'Mis próximas reuniones', 'Mensajes sin leer', 'Actividad reciente', 'Mis días',
	'Del establecimiento', 'Avisos', 'Boletines', 'Efemérides de salud',
]

// The page's own blocks: the reactions and comments below them are not part of it.
const content = (page) => page.locator('.page-viewer')
const headings = (page) => content(page).locator('h2, h3')
const accesos = (page) => page.getByRole('navigation', { name: 'Accesos a las aplicaciones' })
const healthDays = (page) => content(page).locator('.calendar-event .event-title')
const addButton = (page) => page.getByRole('button', { name: 'Agregar a mi calendario' })
const added = (page) => page.locator('[aria-live]').getByText('Las efemérides de salud ya están en tu Calendario.')
const meetings = (page) => content(page).locator('.app-block-widget')
	.filter({ has: page.getByRole('heading', { name: 'Mis próximas reuniones' }) })
const comments = (page) => page.locator('.comment-section')
const commentsTitle = (page) => comments(page).getByRole('heading', { name: 'Comentarios' })
const commentsSort = (page) => comments(page).locator('.comment-section__sort')

/** The comment section, its sort selector included, ends inside the content area. */
const expectCommentsInside = async (page) => {
	const right = async (locator) => {
		const { x, width } = await locator.boundingBox()
		return x + width
	}
	const section = await right(comments(page))
	expect(await right(commentsSort(page)), 'the sort selector ends inside the comments').toBeLessThanOrEqual(section)
	expect(section, 'the comments end inside the content area').toBeLessThanOrEqual(await right(page.getByRole('main')))
}

/** Draws the page of this id in place, and waits for its heading. */
const show = async (page, id, heading) => {
	await page.evaluate((hash) => { window.location.hash = hash }, id)
	await expect(page.getByRole('heading', { level: 1, name: heading, exact: true })).toBeVisible()
}

/** The store apps this spec added, to take away again. */
const installed = []

/** The health days' public link, as the facts give it. */
let efemerides = ''

/** The request of «Agregar a mi calendario». */
const ADD = '/apps/intravox/api/calendar/health-days'

/** Requests without cookies: a session kept from another account would answer for that one. */
const withoutCookies = async (ask) => {
	const context = await requests.newContext({ baseURL: BASE })
	try {
		return await ask(context)
	} finally {
		await context.dispose()
	}
}

/** The health days' calendar in $account's Calendario, as Nextcloud names one that somebody shares: one at most. */
const healthDaysOf = async (account) => (await withoutCookies((request) => calendarsOf(request, account)))
	.filter(({ uri }) => uri === `efemerides-inicio_shared_by_${accounts.jefatura.uid}`)
const calendarOf = (account, uri) => `/remote.php/dav/calendars/${account.uid}/${uri}/`

/** What Calendario answers $account when it writes an event in the calendar. */
const writeIn = (account, calendar) => withoutCookies(async (request) => (await request.put(`${calendar}escrito.ics`, {
	headers: { Authorization: basicAuth(account), 'Content-Type': 'text/calendar' },
	data: vevent({ uid: 'escrito@seam', start: daysOutAt(9, 10), summary: 'Efeméride escrita' }),
})).status())

/** `overwrite.cli.url` as this spec found it; empty when unset. */
let cliUrl = ''

/** Deletes the calendar for good: in the calendar trash bin it would keep its address taken. */
const deleteCalendar = async (request, owner, calendar) => {
	const gone = await request.delete(calendar, {
		headers: { Authorization: basicAuth(owner), 'X-NC-CalDAV-No-Trashbin': '1' },
	})
	expect(gone.status(), await gone.text()).toBe(204)
}

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	importSeed('inicio-links')
	for (const app of STORE_APPS) {
		if (enableStoreApp(app)) installed.push(app)
	}
	installFixtureApp('seam_widgets')
	try {
		cliUrl = occ(['config:system:get', 'overwrite.cli.url']).trim()
	} catch {
		cliUrl = ''
	}
	occ(['config:system:set', 'overwrite.cli.url', '--value', OWN_ORIGIN])
	efemerides = await publishCalendar(request, {
		owner: accounts.jefatura,
		calendar: CALENDAR,
		displayName: CALENDAR_NAME,
		ownOrigin: OWN_ORIGIN,
		events: [
			...DAYS.map((summary, i) => ({ uid: `efemerides-inicio-dia-${i}@seam`, start: daysOutAt(i + 3, 10), summary })),
			...MONTHS.map((summary, i) => ({ uid: `efemerides-inicio-mes-${i}@seam`, start: daysOutAt(i - 20, 10), end: daysOutAt(20, 10), summary })),
		],
	})
	const facts = JSON.parse(readFileSync(new URL('facts.json', SEED), 'utf8'))
	writeFileSync(new URL('facts-efemerides.json', SEED), JSON.stringify({ ...facts, efemerides }))
	occ(['intravox:site', FULL])
})

test.afterAll(async ({ browser, request }) => {
	// «Inicio» is untouched here, so the sample facts replace it.
	occ(['intravox:site', FACTS])
	removeFixtureApp('seam_widgets')
	for (const app of installed) occ(['app:remove', app])
	occ(cliUrl ? ['config:system:set', 'overwrite.cli.url', '--value', cliUrl] : ['config:system:delete', 'overwrite.cli.url'])
	rmSync(new URL('facts-efemerides.json', SEED))
	await deleteCalendar(request, accounts.jefatura, CALENDAR)
	await deleteAsAdmin(browser, [`${PAGES_API}/inicio-links-page`])
})

test('«Inicio» shows its accesos and each section, one heading per block', async ({ page }) => {
	await login(page, accounts.staff, INICIO)

	await expect(headings(page)).toHaveText(HEADINGS, { timeout: 30_000 })
	await expect(content(page).getByText('Solo tú ves esta fila.')).toBeVisible()
	await expect(content(page).getByText('Lo mismo para todo el personal.')).toBeVisible()
	await expect(healthDays(page)).toHaveText(SHOWN_DAYS)
	await expect(content(page).getByRole('link', { name: 'Ver todos los avisos' })).toBeVisible()
	await expect(page.getByRole('main')).toHaveCount(1)
	const title = await commentsTitle(page).boundingBox()
	const sort = await commentsSort(page).boundingBox()
	expect(sort.x, 'on a desktop the sort selector is beside the title').toBeGreaterThan(title.x + title.width)
	expect(sort.y, 'on a desktop the sort selector is beside the title').toBeLessThan(title.y + title.height)
	for (const [group, names] of Object.entries(GROUPS)) {
		await expect(accesos(page).getByRole('list', { name: group }).getByRole('listitem')).toHaveText(names)
	}
	for (const tile of await accesos(page).getByRole('link').all()) {
		const { width, height } = await tile.boundingBox()
		expect(Math.min(width, height)).toBeGreaterThanOrEqual(44)
	}
	await expectWcag21Aa(page)

	// The page holds a path below Nextcloud's root; the link's address is written in the browser.
	const files = accesos(page).getByRole('link', { name: 'Archivos' })
	await expect(files).toHaveAttribute('href', '/apps/files/')
	await expect(files).toHaveAttribute('target', '_self')
	const headers = { requesttoken: await requestToken(page) }
	const stored = await (await page.request.get(INICIO_API, { headers })).json()
	expect(stored.layout.rows[0].widgets[0].items[0].url).toBe('/apps/files/')
	await files.click()
	await expect(page).toHaveURL(/\/apps\/files\//)
	expect(page.context().pages()).toHaveLength(1)
})

test('«Mis próximas reuniones» leaves the health days out for an account that has their calendar', async ({ page, request }) => {
	const viewer = accounts.newcomer
	const own = `/remote.php/dav/calendars/${viewer.uid}/reuniones-inicio/`
	const shared = await request.post(CALENDAR, {
		headers: { Authorization: basicAuth(accounts.jefatura), 'Content-Type': 'application/xml' },
		data: '<o:share xmlns:o="http://owncloud.org/ns" xmlns:d="DAV:"><o:set>'
			+ `<d:href>principal:principals/users/${viewer.uid}</d:href><o:read-write/></o:set></o:share>`,
	})
	expect(shared.ok(), await shared.text()).toBe(true)

	// A calendar of the account's own, with the name of the health days' and a meeting after them all.
	await publishCalendar(request, {
		owner: viewer,
		calendar: own,
		displayName: CALENDAR_NAME,
		ownOrigin: OWN_ORIGIN,
		events: [{ uid: 'reunion-inicio-1@seam', start: daysOutAt(6, 10), summary: 'Reunión de muestra' }],
	})
	try {
		await login(page, viewer, INICIO)
		// Nextcloud's own sample event and birthday may be there too: they leave the meeting its place.
		await expect(meetings(page).getByRole('link', { name: 'Reunión de muestra' })).toBeVisible({ timeout: 30_000 })
		await expect(meetings(page).getByText('Día mundial de muestra')).toHaveCount(0)
		await expect(healthDays(page)).toHaveText(SHOWN_DAYS)

		// This account edits the health days, and still does once it presses the button.
		await addButton(page).click()
		await expect(added(page)).toBeVisible()
		const [edited] = await healthDaysOf(viewer)
		expect(await writeIn(viewer, calendarOf(viewer, edited.uri))).toBe(201)
		await deleteCalendar(request, viewer, `${calendarOf(viewer, edited.uri)}escrito.ics`)
	} finally {
		await deleteCalendar(request, viewer, own)
	}
})

test('a staff member adds the health days to their Calendario from their block, and the meetings stay without them', async ({ page, request }) => {
	const viewer = accounts.staff
	const own = calendarOf(viewer, 'reuniones-agregar')
	page.setDefaultTimeout(30_000)
	await publishCalendar(request, {
		owner: viewer,
		calendar: own,
		displayName: 'Reuniones de muestra',
		ownOrigin: OWN_ORIGIN,
		events: [{ uid: 'reunion-agregar-1@seam', start: daysOutAt(6, 10), summary: 'Reunión de muestra' }],
	})
	try {
		expect(await healthDaysOf(viewer)).toEqual([])
		await login(page, viewer, INICIO)
		await expect(healthDays(page)).toHaveText(SHOWN_DAYS, { timeout: 30_000 })

		// With the keyboard; a second press while the first one waits sends nothing.
		const sent = []
		page.on('request', (request) => { if (request.url().includes(ADD)) sent.push(request) })
		const answer = await hold(page, `**${ADD}`)
		await addButton(page).focus()
		await page.keyboard.press('Enter')
		await answer.requested()
		await expect(addButton(page)).toHaveAttribute('aria-disabled', 'true')
		await page.keyboard.press('Enter')
		await answer.release()
		await expect(added(page)).toBeVisible()
		await expect(addButton(page)).toHaveAttribute('aria-disabled', 'false')
		await expect(addButton(page)).toBeFocused()
		expect(sent).toHaveLength(1)
		expect(sent[0].postData()).toBeNull()
		await expectWcag21Aa(page)

		// Read only, for CalDAV too.
		const [calendar, ...more] = await healthDaysOf(viewer)
		expect(more).toEqual([])
		expect(calendar.isReadOnly).toBe(true)
		const address = calendarOf(viewer, calendar.uri)
		// Nextcloud answers a write it refuses in somebody else's calendar as not found; read, it is there without the event.
		expect(await writeIn(viewer, address)).toBe(404)
		const read = await (await request.get(`${address}?export`, { headers: { Authorization: basicAuth(viewer) } })).text()
		expect(read).toContain(DAYS[0])
		expect(read).not.toContain('Efeméride escrita')

		// In Calendario a health day opens without a field to change it, nor its calendar.
		await page.goto(`/index.php/apps/calendar/listMonth/${daysOutAt(3, 10).toISOString().slice(0, 10)}`)
		await expect(page.getByRole('link', { name: CALENDAR_NAME })).toBeVisible()
		await page.getByText(DAYS[0]).press('Enter')
		const day = page.getByRole('dialog', { name: 'Editor de eventos simple' })
		await expect(day.getByText(DAYS[0])).toBeVisible()
		await expect(day.getByRole('button', { name: CALENDAR_NAME })).toBeDisabled()
		await expect(day.getByRole('textbox')).toHaveCount(0)

		// Calendario's widget has the health days, and the block of the meetings leaves them out.
		expect(await calendarWidgetTitles(request, viewer)).toEqual(expect.arrayContaining(DAYS))
		await page.goto(INICIO)
		await expect(meetings(page).getByRole('link', { name: 'Reunión de muestra' })).toBeVisible({ timeout: 30_000 })
		await expect(meetings(page).getByText('Día mundial de muestra')).toHaveCount(0)

		// Pressed again, nothing changes; taken out of Calendario, it comes back.
		await addButton(page).click()
		await expect(added(page)).toBeVisible()
		expect(await healthDaysOf(viewer)).toEqual([calendar])
		await deleteCalendar(request, viewer, address)
		expect(await healthDaysOf(viewer)).toEqual([])
		await page.reload()
		await addButton(page).click()
		await expect(added(page)).toBeVisible()
		expect(await healthDaysOf(viewer)).toEqual([calendar])
	} finally {
		for (const { uri } of await healthDaysOf(viewer)) await deleteCalendar(request, viewer, calendarOf(viewer, uri))
		await deleteCalendar(request, viewer, own)
	}
})

test('where Nextcloud does not let the account share, the button says so', async ({ page, request }) => {
	/** The web server reads the setting a moment after occ writes it. */
	const sharing = async (enabled) => {
		occ(enabled ? ['config:app:delete', 'core', 'shareapi_enabled'] : ['config:app:set', 'core', 'shareapi_enabled', '--value', 'no'])
		await expect.poll(async () => {
			const answer = await request.get('/ocs/v2.php/cloud/capabilities?format=json', { headers: ocsHeaders(accounts.staff) })
			return (await answer.json()).ocs.data.capabilities.files_sharing.api_enabled
		}, { timeout: 30_000 }).toBe(enabled)
	}
	await login(page, accounts.staff, INICIO)
	await expect(addButton(page)).toBeVisible({ timeout: 30_000 })
	try {
		await sharing(false)
		await addButton(page).click()
		await expect(page.locator('[aria-live]').getByText('No se pudieron agregar. Inténtalo de nuevo.')).toBeVisible()
		await expect(addButton(page)).toBeFocused()
		expect(await healthDaysOf(accounts.staff)).toEqual([])
	} finally {
		await sharing(true)
	}
})

test('only the health days\' block has the button, and only for an account', async ({ page, browser, request }) => {
	const block = (order, externalIcsUrls, calendarIds = []) => ({ id: `calendar-widget-${order}`, type: 'calendar', column: 1, order, title: `Agenda ${order}`, externalIcsUrls, calendarIds, dateRange: 'upcoming', limit: 4 })
	const other = `${efemerides}&agenda=otra`
	writeSeedPage('inicio-agendas', {
		uniqueId: 'inicio-agendas-page',
		title: 'Agendas de muestra',
		layout: { rows: [{ id: 'row-1', columns: 1, widgets: [block(1, [other]), block(2, [efemerides, other]), block(3, [efemerides], ['agenda-propia'])] }] },
	})
	importSeed('inicio-agendas')
	const anonymous = await browser.newContext()
	try {
		await login(page, accounts.staff, INICIO)
		await expect(addButton(page)).toHaveCount(1)
		await show(page, 'inicio-agendas-page', 'Agendas de muestra')
		await expect(content(page).locator('.calendar-widget').filter({ has: page.locator('.calendar-event') })).toHaveCount(3)
		await expect(addButton(page)).toHaveCount(0)

		const share = await anonymous.newPage()
		const token = await createLanguageShare(request)
		await share.goto(`/index.php/apps/intravox/s/${token}#page-inicio`)
		await expect(share.locator('.calendar-event .event-title')).toHaveText(SHOWN_DAYS)
		await expect(addButton(share)).toHaveCount(0)

		// The same share with a session, at each address that opens one.
		for (const address of [`s/${token}`, `?share=${token}`]) {
			const signedIn = await page.context().newPage()
			await signedIn.goto(`/index.php/apps/intravox/${address}#page-inicio`)
			await expect(signedIn.locator('.public-content')).toBeVisible()
			await expect(signedIn.locator('.calendar-event .event-title')).toHaveText(SHOWN_DAYS)
			await expect.soft(addButton(signedIn), `no button for an account at ${address.replace(token, '<token>')}`).toHaveCount(0)
			await signedIn.close()
		}

		// The server refuses whoever has no session, and a session's request that another site sends.
		const refused = await anonymous.request.post(`/index.php${ADD}`, { headers: { requesttoken: await requestToken(share) } })
		expect(refused.status()).toBe(401)
		expect((await page.request.post(`/index.php${ADD}`)).status()).toBe(412)
		expect(await healthDaysOf(accounts.staff)).toEqual([])

		// What a request names is not read: the calendar goes to the session's own account.
		const named = await page.request.post(`/index.php${ADD}`, {
			headers: { requesttoken: await requestToken(page) },
			data: { userId: accounts.service.uid, link: other, calendar: 'agenda-propia' },
		})
		expect(named.status()).toBe(200)
		expect(await healthDaysOf(accounts.service)).toEqual([])
		const [{ uri }] = await healthDaysOf(accounts.staff)
		await deleteCalendar(request, accounts.staff, calendarOf(accounts.staff, uri))
	} finally {
		await anonymous.close()
		await deleteAsAdmin(browser, [`${PAGES_API}/inicio-agendas-page`])
	}
})

test('«Inicio» lists the newest four avisos, newest first, each with its team', async ({ page, browser, request }) => {
	const run = Date.now()
	const context = await browser.newContext()
	const jefatura = await context.newPage()
	const headers = await sessionHeaders(jefatura, accounts.jefatura)
	const posted = []
	try {
		// Later than any other aviso of the instance, ten seconds apart, the oldest first.
		const later = Math.floor(run / 1000) + 60
		for (let i = 1; i <= 5; i++) {
			const aviso = await createAviso(jefatura, headers, `Aviso ${i} del sector ${run}`, 'es/Avisos/Sector Norte')
			posted.push(aviso)
			await modifiedAt(request, `Avisos/Sector Norte/${aviso.id}`, later + i * 10)
		}
		const newest = posted.map((aviso) => aviso.title).reverse().slice(0, 4)

		await login(page, accounts.staff, INICIO)
		await expect(content(page).locator('.news-item').getByRole('heading')).toHaveText(newest, { timeout: 30_000 })
		for (const title of newest) await expectAvisoTeam(page, title, 'Sector Norte')
	} finally {
		await context.close()
		await deleteAsAdmin(browser, posted.map((aviso) => `${PAGES_API}/${aviso.uniqueId}`))
	}
})

test('the accesos work with Nextcloud below a path', async ({ page }) => {
	await login(page, accounts.staff, INICIO)
	// Both pages loaded once, so that drawing them again asks the server for nothing.
	await expect(accesos(page)).toBeVisible()
	await show(page, 'page-ayuda', 'Ayuda')
	await show(page, 'page-inicio', 'Inicio')
	// The instance serves at the root: stand in for one below «/nube».
	await page.evaluate(() => { window._oc_webroot = '/nube' })
	await show(page, 'page-ayuda', 'Ayuda')
	await show(page, 'page-inicio', 'Inicio')
	await expect(accesos(page).getByRole('link', { name: 'Archivos' })).toHaveAttribute('href', '/nube/apps/files/')
})

test('on a phone «Inicio» is one column and the accesos scroll sideways', async ({ page }) => {
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, accounts.staff, INICIO)
	await expect(headings(page)).toHaveText(HEADINGS, { timeout: 30_000 })

	const blocks = await content(page).locator('.app-block-widget').all()
	const lefts = await Promise.all(blocks.map(async (block) => Math.round((await block.boundingBox()).x)))
	expect(lefts).toHaveLength(5)
	expect(new Set(lefts).size, 'the blocks share one column').toBe(1)

	const sideways = (el) => el.scrollWidth - el.clientWidth
	expect(await accesos(page).evaluate(sideways)).toBeGreaterThan(0)
	expect(await page.locator('html').evaluate(sideways)).toBe(0)
	expect(await content(page).evaluate(sideways)).toBe(0)
	const row = await accesos(page).boundingBox()
	expect(row.x + row.width, 'the row stays on the screen').toBeLessThanOrEqual(390)
	// The keyboard alone reaches the last tile, which the row scrolls into view.
	const links = accesos(page).getByRole('link')
	await links.first().focus()
	for (let i = 1; i < 10; i++) await page.keyboard.press('Tab')
	await expect(links.last()).toBeFocused()
	await expect(links.last()).toBeInViewport({ ratio: 0.8 })
	expect(await accesos(page).evaluate((el) => el.scrollLeft)).toBeGreaterThan(0)
	await expectWcag21Aa(page)

	await expectCommentsInside(page)
	await show(page, 'page-ayuda', 'Ayuda')
	await expectCommentsInside(page)
})

test('«Metas sanitarias» shows once its widget is registered, with no edit to the page', async ({ page, request }) => {
	const before = await readInicio(request)
	const answered = page.waitForResponse((r) => r.url().includes('/api/app-block/estadistica-metas'), { timeout: 30_000 })
	await login(page, accounts.staff, INICIO)
	await answered
	await expect(headings(page)).toHaveText(HEADINGS)
	await expect(content(page).getByText('Metas sanitarias')).toHaveCount(0)

	installFixtureApp('seam_metas')
	try {
		// Nextcloud keeps the enabled apps cached for some seconds after an occ write.
		await expect(async () => {
			await page.reload()
			await expect(headings(page)).toHaveText([...HEADINGS, 'Metas sanitarias'], { timeout: 5000 })
		}).toPass({ timeout: 60_000 })
		expect((await readInicio(request)).equals(before), 'the page was not edited').toBe(true)
	} finally {
		removeFixtureApp('seam_metas')
	}
})

test('«Tu día» shows its heading and line with its first block, and never to a viewer without blocks', async ({ page, browser, request }) => {
	const MY_DAYS_API = '/apps/intravox/api/app-block/recursos_humanos-mis-dias'
	const context = await browser.newContext()
	const jefatura = await context.newPage()
	const sections = (viewer) => content(viewer).getByRole('heading', { level: 2 })
	const line = (viewer) => content(viewer).getByText('Solo tú ves esta fila.')
	/** Opens «Inicio» at the «Tu día» section with its block's answer held: neither its heading nor its line shows. */
	const openHeld = async (viewer) => {
		const answer = await hold(viewer, `**${MY_DAYS_API}*`)
		const settled = watchApi(viewer)
		await viewer.goto('/index.php/apps/intravox/#page-inicio#h-tu-dia')
		await answer.requested()
		await expect(sections(viewer)).toHaveText(['Del establecimiento'])
		await expect(line(viewer)).toBeHidden()
		return { release: answer.release, settled }
	}
	try {
		occ(['intravox:site', MY_DAY])
		// The staff account is in this group and the jefatura is not.
		occ(['app:enable', 'seam_widgets', '--groups', 'IntraVox Users'])
		await login(jefatura, accounts.jefatura)
		await login(page, accounts.staff)
		// Nextcloud keeps the enabled apps cached for some seconds after an occ write.
		const items = async (viewer) => (await (await viewer.request.get(`/index.php${MY_DAYS_API}`)).json()).items.length
		await expect.poll(() => items(jefatura), { timeout: 60_000 }).toBe(0)
		await expect.poll(() => items(page), { timeout: 60_000 }).toBe(1)
		const before = await readInicio(request)

		// Low enough that the section starts below the screen.
		await page.setViewportSize({ width: 1280, height: 300 })
		const staff = await openHeld(page)
		await page.getByRole('button', { name: 'Estructura de páginas' }).click()
		await page.getByRole('tab', { name: 'En esta página' }).click()
		const toc = page.getByRole('tabpanel', { name: 'En esta página' }).getByRole('button')
		await expect(toc).toHaveText(['Del establecimiento'])
		await staff.release()
		await expect(sections(page)).toHaveText(['Tu día', 'Del establecimiento'])
		await expect(line(page)).toBeVisible()
		// The contents list names the section, and the link to it reaches it.
		await expect(toc).toHaveText(['Tu día', 'Del establecimiento'])
		await expect(sections(page).first()).toBeInViewport()

		const other = await openHeld(jefatura)
		await other.release()
		await other.settled()
		await expect(sections(jefatura)).toHaveText(['Del establecimiento'])
		await expect(line(jefatura)).toBeHidden()
		// Whoever edits the page sees the section all the same.
		await jefatura.getByRole('button', { name: 'Editar página', exact: true }).click()
		await expect(jefatura.getByRole('heading', { level: 2, name: 'Tu día' })).toBeVisible()
		await leaveEditMode(jefatura)

		expect((await readInicio(request)).equals(before), 'the page file is unchanged').toBe(true)
	} finally {
		await context.close()
		// Enabled for everyone again.
		occ(['app:enable', 'seam_widgets'])
		occ(['intravox:site', FULL])
	}
})

test('an app not in the facts has no tile and no block', async ({ page }) => {
	// The sample facts name Archivos, Calendario and Talk, and no Efemérides link; the fixture
	// widgets stay registered.
	occ(['intravox:site', FACTS])
	try {
		await login(page, accounts.staff, INICIO)
		await expect(headings(page)).toHaveText(
			['Tu día', 'Mis próximas reuniones', 'Mensajes sin leer', 'Del establecimiento', 'Avisos'],
			{ timeout: 30_000 },
		)
		await expect(accesos(page).getByRole('list')).toHaveCount(1)
		await expect(accesos(page).getByRole('link')).toHaveText(['Archivos', 'Calendario', 'Talk'])
		await expect(content(page).locator('.calendar-widget')).toHaveCount(0)
		await expect(addButton(page)).toHaveCount(0)
		// The avisos end in a link to every one of them, inside the app.
		const all = content(page).getByRole('link', { name: 'Ver todos los avisos' })
		await expect(all).toHaveAttribute('target', '_self')
		await all.click()
		await expect(page.getByRole('heading', { level: 1, name: 'Avisos', exact: true })).toBeVisible()
	} finally {
		occ(['intravox:site', FULL])
	}
})

/** Opens the accesos in the links editor, from «Inicio»; answers its dialog. The buttons are reached with the keyboard: they move as the pointer nears. */
const editAccesos = async (page) => {
	const press = async (button) => {
		await button.focus()
		await page.keyboard.press('Enter')
	}
	await press(page.getByRole('button', { name: 'Editar página', exact: true }))
	await press(page.locator('.widget-wrapper').filter({ has: accesos(page) }).getByRole('button', { name: 'Editar widget' }))
	return page.getByRole('dialog', { name: 'Editar enlaces' })
}

/** The page's requests for the page tree, from here on. */
const treeLoads = (page) => {
	const loads = []
	page.on('request', (sent) => { if (sent.url().includes('/apps/intravox/api/pages/tree')) loads.push(sent.url()) })
	return loads
}

test('the jefatura\'s save in the editor keeps the accesos\' groups', async ({ page, request }) => {
	const written = await readInicio(request)
	try {
		page.setDefaultTimeout(20_000)
		await login(page, accounts.jefatura, INICIO)
		const trees = treeLoads(page)
		const dialog = await editAccesos(page)
		await expect(dialog.getByRole('combobox', { name: 'Diseño:' })).toHaveValue('row')
		const group = dialog.getByRole('textbox', { name: 'Grupo:' })
		// Only the one-row layout asks for a group.
		await dialog.getByRole('combobox', { name: 'Diseño:' }).selectOption('list')
		await expect(group).toHaveCount(0)
		await dialog.getByRole('combobox', { name: 'Diseño:' }).selectOption('row')
		await expect(group).toHaveCount(10)
		await expect(group.first()).toHaveValue('Día a día')
		await group.first().fill('Cada día')
		// Each load holds a lock on every page file until it ends: loads in a row keep a save out.
		expect(trees, 'the ten links\' page pickers share one load of the page tree').toHaveLength(1)
		await dialog.getByRole('button', { name: 'Guardar' }).click()
		await savePage(page)

		await expect(accesos(page).getByRole('list', { name: 'Cada día' }).getByRole('link')).toHaveText(['Archivos'])
		await page.reload()
		await expect(accesos(page).getByRole('list', { name: 'Cada día' }).getByRole('link')).toHaveText(['Archivos'])
		await expect(accesos(page).getByRole('list', { name: 'Día a día' }).getByRole('link')).toHaveText(['Calendario', 'Talk', 'Contactos'])
	} finally {
		await restoreInicio(request, written)
		occ(['intravox:site', FULL])
	}
})

test('a link added in the editor loads the page tree afresh', async ({ page }) => {
	const settled = watchApi(page)
	await login(page, accounts.jefatura, INICIO)
	const trees = treeLoads(page)
	const dialog = await editAccesos(page)
	await expect(dialog.getByRole('textbox', { name: 'Grupo:' })).toHaveCount(10)
	await settled()
	await dialog.getByRole('button', { name: 'Añadir enlace' }).click()
	await expect(dialog.getByRole('textbox', { name: 'Grupo:' })).toHaveCount(11)
	await expect.poll(() => trees.length).toBe(2)
	await settled()
	await dialog.getByRole('button', { name: 'Cancelar' }).click()
	await expect(dialog).toHaveCount(0)
	await leaveEditMode(page)
})

test('a links block keeps each link\'s target, and a row without a title or groups is named «Enlaces»', async ({ page }) => {
	await login(page, accounts.staff, '/apps/intravox/#inicio-links-page')

	const link = (name) => content(page).getByRole('link', { name, exact: true })
	await expect(link('Sitio externo')).toHaveAttribute('target', '_blank')
	await expect(link('Sitio externo')).toHaveAttribute('rel', 'noopener noreferrer')
	await expect(link('Sitio en esta pestaña')).toHaveAttribute('target', '_self')
	const row = page.getByRole('navigation', { name: 'Enlaces' })
	await expect(row.getByRole('link', { name: 'Enlace sin grupo' })).toHaveAttribute('target', '_blank')
	await expect(row.getByRole('list')).not.toHaveAttribute('aria-labelledby', /.*/)
})
