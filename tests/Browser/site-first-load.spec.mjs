// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A page picked while the first load is still running (ticket APS-Conecta/IntraVox#111): by a
// menu click or a change of the address's hash, with the first load held at its page list or
// at its first page, it is the page left open once the held request ends. The same holds for a
// pick made while a hash change's page is still being looked up. A request that a newer pick
// replaced neither reports its failure nor ends the loading state, and a page created over a
// newer pick is not put in edit mode.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { PAGES_API } from './support/avisos.mjs'
import { FACTS } from './support/inicio.mjs'
import { importSeed, occ } from './support/instance.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

const PAGE_LIST = /\/apps\/intravox\/api\/pages$/

const ayuda = (page) => page.locator('a.nav-link', { hasText: 'Ayuda' })
const ayudaId = async (page) => (await ayuda(page).getAttribute('href')).slice(1)
const heading = (page, name) => page.getByRole('heading', { level: 1, name })
const pageRequest = (id) => new RegExp(`/apps/intravox/api/pages/${id}$`)

/** Holds the first request for $url until it is released or aborted; later ones pass. */
async function hold(page, url) {
	let held
	await page.route(url, (route) => {
		if (held) return route.continue()
		held = route
	})
	return {
		requested: () => expect.poll(() => Boolean(held)).toBe(true),
		release: () => held.continue(),
		abort: () => held.abort(),
	}
}

/** Starts counting the app's requests in flight; the returned wait ends when only $left are. */
function watchApi(page) {
	let pending = 0
	const api = (request) => request.url().includes('/apps/intravox/api/')
	page.on('request', (request) => { if (api(request)) pending++ })
	for (const event of ['requestfinished', 'requestfailed']) {
		page.on(event, (request) => { if (api(request)) pending-- })
	}
	// Two frames let the app act on an answer before the count of requests in flight is read.
	const frames = () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
	// The count is read on both sides of them: an answer that arrives during them is not yet acted on.
	return (left = 0) => expect.poll(async () => {
		const before = pending
		await frames()
		return before === left ? pending : before
	}).toBe(left)
}

/** The held request ends, the app settles, and the picked page is still open. */
async function releaseAndKeep(held, settled, picked) {
	await held.release()
	await settled()
	await expect(picked).toBeVisible()
}

/** Each way of picking a page, with the heading of the page it picks. */
const PICKS = {
	'menu click': { name: 'Ayuda', pick: (page) => ayuda(page).click() },
	'hash change': { name: 'Sector Norte', pick: (page) => page.evaluate(() => { window.location.hash = '#page-equipo-12' }) },
}

/** A pick by address hash of Ayuda, with $anchor after the page's id. */
const hashToAyuda = (anchor = '') => ({ name: 'Ayuda', pick: async (page) => {
	await page.evaluate((hash) => { window.location.hash = hash }, await ayudaId(page) + anchor)
} })

const HELD = {
	// A direct link, so the first load has a page of its own to open once the list answers.
	// It is already on Sector Norte, so a hash picks another page.
	'page list': {
		path: '/apps/intravox/?page=page-equipo-12',
		url: PAGE_LIST,
		picks: { ...PICKS, 'hash change': hashToAyuda(), 'section link': hashToAyuda('#h-seccion') },
	},
	'first page': { path: '/apps/intravox/', url: pageRequest('page-[^/?]+'), picks: PICKS },
}

for (const [what, { path, url, picks }] of Object.entries(HELD)) {
	for (const [how, { name, pick }] of Object.entries(picks)) {
		test(`a ${how} while the ${what} is held keeps the picked page open`, async ({ page }) => {
			await login(page, accounts.staff)
			const held = await hold(page, url)
			const settled = watchApi(page)
			await page.goto(path)
			await held.requested()

			await pick(page)
			const picked = heading(page, name)
			await expect(picked).toBeVisible()
			if (url === PAGE_LIST) await expect(page.locator('#intravox-main-content')).toBeVisible()

			await releaseAndKeep(held, settled, picked)
		})
	}
}

test('a menu click while a hash change\'s page is looked up keeps the picked page open', async ({ page }) => {
	await login(page, accounts.staff)
	// A page outside the list is looked up on the server before it opens. Out of the list here
	// whatever the site command indexes.
	await page.route(PAGE_LIST, async (route) => {
		const response = await route.fetch()
		const pages = await response.json()
		await route.fulfill({ response, json: pages.filter((p) => p.uniqueId !== 'page-equipo-12') })
	})
	const lookup = await hold(page, pageRequest('page-equipo-12'))
	const settled = watchApi(page)
	await page.goto('/apps/intravox/')
	await expect(ayuda(page)).toBeVisible()
	await settled()

	await page.evaluate(() => { window.location.hash = '#page-equipo-12' })
	await lookup.requested()
	await ayuda(page).click()
	const picked = heading(page, 'Ayuda')
	await expect(picked).toBeVisible()

	await releaseAndKeep(lookup, settled, picked)
})

test('a failed request that a newer pick replaced shows no error and keeps the loading state', async ({ page }) => {
	await login(page, accounts.staff)
	const first = await hold(page, HELD['first page'].url)
	const settled = watchApi(page)
	await page.goto(HELD['first page'].path)
	await first.requested()

	const second = await hold(page, pageRequest(await ayudaId(page)))
	await ayuda(page).click()
	await second.requested()
	await first.abort()
	await settled(1)
	const loading = page.locator('.loading[role=status]')
	const toast = page.getByText('No se pudo cargar la página')
	await expect(toast).toHaveCount(0)
	await expect(loading).toBeVisible()

	await releaseAndKeep(second, settled, heading(page, 'Ayuda'))
	await expect(loading).toHaveCount(0)
	await expect(toast).toHaveCount(0)
})

test('a page list that answers after a pick keeps the pick\'s loading state', async ({ page }) => {
	await login(page, accounts.staff)
	const list = await hold(page, PAGE_LIST)
	const settled = watchApi(page)
	await page.goto(HELD['page list'].path)
	await list.requested()

	const pick = await hold(page, pageRequest(await ayudaId(page)))
	await ayuda(page).click()
	await pick.requested()
	await list.release()
	await settled(1)
	await expect(page.locator('.loading[role=status]')).toBeVisible()

	await releaseAndKeep(pick, settled, heading(page, 'Ayuda'))
})

/** The pages the create test made, deleted as the admin whether or not it passed. */
const created = []

test.afterAll(async ({ browser }) => {
	if (!created.length) return
	const context = await browser.newContext()
	const page = await context.newPage()
	const headers = await sessionHeaders(page, ADMIN)
	for (const id of created) {
		const response = await page.request.delete(`${PAGES_API}/${id}`, { headers })
		expect(response.status(), await response.text()).toBe(200)
	}
	await context.close()
})

test('a page created while another is picked is not put in edit mode', async ({ page }) => {
	// Counted from before the login lands on the app, whose first requests the wait must see end.
	const settled = watchApi(page)
	await login(page, accounts.jefatura, HELD['first page'].path)
	const locks = []
	page.on('request', (request) => {
		if (request.method() === 'POST' && /\/api\/pages\/[^/]+\/lock$/.test(request.url())) locks.push(request.url())
	})
	// The seeded pages have readable ids: a UUID one is the page this test creates.
	const opening = await hold(page, pageRequest('page-[0-9a-f-]{36}'))

	await page.locator('.header-right').getByRole('button', { name: 'Acciones' }).click()
	await page.getByRole('menuitem', { name: 'Página nueva' }).click()
	await page.locator('#new-page-title').fill(`Página nueva ${Date.now()}`)
	const creation = page.waitForResponse((r) => r.request().method() === 'POST' && PAGE_LIST.test(r.url()))
	await page.locator('#new-page-title').press('Enter')
	// The server mints the id: it is in the answer, not in what the app sent.
	created.push((await (await creation).json()).uniqueId)
	await opening.requested()

	await ayuda(page).click()
	const picked = heading(page, 'Ayuda')
	await expect(picked).toBeVisible()

	await releaseAndKeep(opening, settled, picked)
	await expect(page.locator('.page-title-input')).toHaveCount(0)
	expect(locks).toEqual([])
})
