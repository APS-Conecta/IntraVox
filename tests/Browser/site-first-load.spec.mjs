// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A page picked while the first load is still running (ticket APS-Conecta/IntraVox#111): by a
// menu click or a change of the address's hash, with the first load held at its page list or
// at its first page, it is the page left open once the held request ends. The same holds for a
// pick made while a hash change's page is still being looked up.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { FACTS } from './support/inicio.mjs'
import { importSeed, occ } from './support/instance.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

const HELD = {
	// A direct link, so the first load has a page of its own to open once the list answers.
	'page list': { path: '/apps/intravox/?page=page-equipo-12', url: /\/apps\/intravox\/api\/pages$/ },
	'first page': { path: '/apps/intravox/', url: /\/apps\/intravox\/api\/pages\/page-[^/?]+$/ },
}

/** Each way of picking a page, with the heading of the page it picks. */
const PICKS = {
	'menu click': { heading: 'Ayuda', pick: (page) => page.locator('a.nav-link', { hasText: 'Ayuda' }).click() },
	'hash change': { heading: 'Sector Norte', pick: (page) => page.evaluate(() => { window.location.hash = '#page-equipo-12' }) },
}

/** A direct link already on Sector Norte picks another page, so the two differ. */
const listHashPick = { heading: 'Ayuda', pick: async (page) => {
	const id = (await page.locator('a.nav-link', { hasText: 'Ayuda' }).getAttribute('href')).slice(1)
	await page.evaluate((hash) => { window.location.hash = hash }, id)
} }

/** Starts counting the app's requests in flight; the returned wait ends when none is left. */
function watchApi(page) {
	let pending = 0
	const api = (request) => request.url().includes('/apps/intravox/api/')
	page.on('request', (request) => { if (api(request)) pending++ })
	for (const event of ['requestfinished', 'requestfailed']) {
		page.on(event, (request) => { if (api(request)) pending-- })
	}
	// Two frames let the app act on an answer before the count of requests in flight is read.
	const frames = () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
	return () => expect.poll(async () => { await frames(); return pending }).toBe(0)
}

for (const [held, { path, url }] of Object.entries(HELD)) {
	for (const [how, spec] of Object.entries(PICKS)) {
		const { heading, pick } = held === 'page list' && how === 'hash change' ? listHashPick : spec
		test(`a ${how} while the ${held} is held keeps the picked page open`, async ({ page }) => {
			await login(page, accounts.staff)
			let release
			await page.route(url, (route) => {
				if (release) return route.continue()
				release = () => route.continue()
			})
			const settled = watchApi(page)
			await page.goto(path)
			await expect.poll(() => Boolean(release)).toBe(true)

			await pick(page)
			const picked = page.getByRole('heading', { level: 1, name: heading })
			await expect(picked).toBeVisible()

			await release()
			await settled()
			await expect(picked).toBeVisible()
		})
	}
}

test('a menu click while a hash change\'s page is looked up keeps the picked page open', async ({ page }) => {
	await login(page, accounts.staff)
	// A page outside the list is looked up on the server before it opens. Out of the list here
	// whatever the site command indexes.
	await page.route(/\/apps\/intravox\/api\/pages$/, async (route) => {
		const response = await route.fetch()
		const pages = await response.json()
		await route.fulfill({ response, json: pages.filter((p) => p.uniqueId !== 'page-equipo-12') })
	})
	let release
	await page.route(/\/apps\/intravox\/api\/pages\/page-equipo-12$/, (route) => {
		if (release) return route.continue()
		release = () => route.continue()
	})
	const settled = watchApi(page)
	await page.goto('/apps/intravox/')
	await expect(page.locator('a.nav-link', { hasText: 'Ayuda' })).toBeVisible()
	await settled()

	await page.evaluate(() => { window.location.hash = '#page-equipo-12' })
	await expect.poll(() => Boolean(release)).toBe(true)
	await page.locator('a.nav-link', { hasText: 'Ayuda' }).click()
	const picked = page.getByRole('heading', { level: 1, name: 'Ayuda' })
	await expect(picked).toBeVisible()

	await release()
	await settled()
	await expect(picked).toBeVisible()
})
