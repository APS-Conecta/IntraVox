// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command's avisos (ticket APS-Conecta/IntraVox#40, spec APS-Conecta/IntraVox#34 «The
// site command»): the Avisos page, «Avisos/Establecimiento», a folder per public team and the
// «Aviso» template. The command notifies nobody, a new team gets its folder, a removed team's
// folder stays and a renamed team's avisos move with it. The seed's ids are its own.
// The spec starts from no «Avisos» folder, since another spec's seed writes one of its own.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { avisoFromTemplate, createAviso, PAGES_API } from './support/avisos.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { expectTrailFromInicio, menuWithoutInicio } from './support/breadcrumb.mjs'
import { basicAuth, createLanguageShare, notificationsOf } from './support/dav.mjs'
import { BASE, importSeed, occ, SEAM } from './support/instance.mjs'
import { expectAvisoTeam } from './support/news.mjs'

const FACTS = `${SEAM}/support/seeds/site-avisos/facts.json`
const CHANGED = `${SEAM}/support/seeds/site-avisos/facts-changed.json`

const FILES = `${BASE}/remote.php/dav/files/${ADMIN.uid}/IntraVox/es`
const dav = { Authorization: basicAuth(ADMIN) }

const APP = '/index.php/apps/intravox/'
const run = Date.now()
const TEAM_AVISO = `Reunión del sector ${run}`
const ESTABLISHMENT_AVISO = `Corte de luz ${run}`

test.describe.configure({ mode: 'serial' })

/**
 * The aviso notifications the staff account holds. Its own request context: a context keeps
 * the session cookie, which would sign later DAV requests as the staff account.
 */
async function avisoNotifications(playwright) {
	const context = await playwright.request.newContext()
	const notifications = await notificationsOf(context, accounts.staff)
	await context.dispose()
	return notifications.filter((n) => n.object_type === 'aviso').length
}

/** Sets the modification time of the page $path (under the language folder) to $seconds. */
async function modifiedAt(request, path, seconds) {
	const url = `${FILES}/${path}/${path.split('/').pop()}.json`
	const content = await (await request.get(url, { headers: dav })).body()
	const written = await request.put(url, { headers: { ...dav, 'X-OC-Mtime': String(seconds) }, data: content })
	expect(written.ok()).toBe(true)
}

test.beforeAll(async ({ playwright }) => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	const request = await playwright.request.newContext()
	for (const folder of ['Avisos', '_templates/aviso']) {
		const gone = await request.delete(`${FILES}/${folder}`, { headers: dav })
		expect([204, 404]).toContain(gone.status())
	}
	await request.dispose()
	const before = await avisoNotifications(playwright)
	occ(['intravox:site', FACTS])
	expect(await avisoNotifications(playwright), 'the run of the command notified the staff of an aviso').toBe(before)
})

/**
 * What the tests posted, deleted afterwards as the admin: the pages the app's page list holds
 * would otherwise change what the next spec's browser opens first.
 */
const posted = []

test.afterAll(async ({ browser }) => {
	const context = await browser.newContext()
	const page = await context.newPage()
	const headers = await sessionHeaders(page, ADMIN)
	for (const url of posted) {
		const response = await page.request.delete(url, { headers })
		expect(response.status(), await response.text()).toBe(200)
	}
	await context.close()
})

test('Avisos lists the avisos of the establishment and of a team, newest first', async ({ page, browser, request, playwright }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const older = await createAviso(page, headers, TEAM_AVISO, 'es/Avisos/Sector Litoral')
	const newer = await createAviso(page, headers, ESTABLISHMENT_AVISO, 'es/Avisos/Establecimiento')
	posted.push(`${PAGES_API}/${older.uniqueId}`, `${PAGES_API}/${newer.uniqueId}`)
	const now = Math.floor(Date.now() / 1000)
	await modifiedAt(request, `Avisos/Sector Litoral/${older.id}`, now - 7200)
	await modifiedAt(request, `Avisos/Establecimiento/${newer.id}`, now - 3600)

	const context = await browser.newContext()
	const staff = await context.newPage()
	await login(staff, accounts.staff, `${APP}#page-avisos`)
	await expectAvisoTeam(staff, TEAM_AVISO, 'Sector Litoral')
	await expectAvisoTeam(staff, ESTABLISHMENT_AVISO, 'Establecimiento')
	for (const folderPage of ['Establecimiento', 'Sector Litoral']) {
		await expect(staff.locator('.news-item').getByRole('heading', { name: folderPage, exact: true })).toHaveCount(0)
	}
	const titles = await staff.locator('.news-item').getByRole('heading').allInnerTexts()
	expect(titles.filter((title) => title.endsWith(String(run)))).toEqual([ESTABLISHMENT_AVISO, TEAM_AVISO])
	await expectWcag21Aa(staff)

	await staff.goto(`${APP}#page-equipo-960`)
	await expect(staff.getByRole('heading', { level: 1, name: 'Sector Litoral' })).toBeVisible()
	await expect(staff.locator('.news-item').getByRole('heading', { name: TEAM_AVISO })).toBeVisible()
	await expect(staff.locator('.news-item').getByRole('heading', { name: ESTABLISHMENT_AVISO })).toHaveCount(0)

	const trail = ['Inicio', 'Avisos', 'Sector Litoral', TEAM_AVISO]
	const restore = await menuWithoutInicio(browser)
	try {
		await staff.goto(`${APP}#${older.uniqueId}`)
		await expectTrailFromInicio(staff, trail)

		// The same trail for an anonymous visitor of the language folder's public share.
		const owner = await playwright.request.newContext()
		const token = await createLanguageShare(owner)
		const visitor = await playwright.request.newContext()
		const shared = await visitor.get(`${BASE}/index.php/apps/intravox/api/share/${token}/page/${older.uniqueId}`)
		expect(shared.status(), await shared.text()).toBe(200)
		expect((await shared.json()).breadcrumb.map((entry) => entry.title)).toEqual(trail)
		await owner.dispose()
		await visitor.dispose()
	} finally {
		await restore()
	}
	await context.close()
})

test('«Nueva página» offers «Aviso», a draft that notifies nobody, with reactions and no comments', async ({ page, playwright }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = `Aviso desde la plantilla ${run}`
	await page.goto(`${APP}#page-avisos-establecimiento`)
	await expect(page.getByRole('heading', { level: 1, name: 'Establecimiento' })).toBeVisible()
	const before = await avisoNotifications(playwright)
	const uniqueId = await avisoFromTemplate(page, title)
	posted.push(`${PAGES_API}/${uniqueId}`)

	await page.goto(`${APP}#${uniqueId}`)
	await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible()
	await expect(page.getByText('Escribe aquí tu aviso.')).toBeVisible()
	await expect(page.locator('.reaction-bar')).toBeVisible()
	await expect(page.locator('.comment-section')).toHaveCount(0)
	const refused = await page.request.post(`${PAGES_API}/${uniqueId}/comments`, { headers, data: { message: 'Enterado' } })
	expect(refused.status(), await refused.text()).toBe(403)
	// The template's aviso is a draft: nothing reaches the staff's bell.
	expect(await avisoNotifications(playwright), 'a draft aviso notified the staff').toBe(before)

	// Another page keeps the site-wide behaviour.
	await page.goto(`${APP}#page-inicio`)
	await expect(page.locator('.comment-section')).toBeVisible()
	const accepted = await page.request.post(`${PAGES_API}/page-inicio/comments`, { headers, data: { message: 'Enterado' } })
	expect(accepted.status(), await accepted.text()).toBe(201)
	posted.push(`/index.php/apps/intravox/api/comments/${(await accepted.json()).id}`)
})

test('a renamed team keeps its avisos, a new one gets a folder and a removed one keeps it', async ({ page, request, playwright }) => {
	const before = await avisoNotifications(playwright)
	occ(['intravox:site', CHANGED])
	expect(await avisoNotifications(playwright), 'the run of the command notified the staff of an aviso').toBe(before)

	const folder = (name) => request.fetch(`${FILES}/Avisos/${encodeURIComponent(name)}`, { method: 'PROPFIND', headers: { ...dav, Depth: '0' } })
	expect((await folder('Programa Respiratorio')).status()).toBe(207)
	expect((await folder('Vacunatorio Móvil')).status()).toBe(207)
	expect((await folder('Sector Litoral')).status()).toBe(404)
	expect((await folder('Dirección')).status()).toBe(404)

	await login(page, accounts.staff, `${APP}#page-equipo-960`)
	await expect(page.getByRole('heading', { level: 1, name: 'Sector Bahía' })).toBeVisible()
	await expect(page.locator('.news-item').getByRole('heading', { name: TEAM_AVISO })).toBeVisible()
})
