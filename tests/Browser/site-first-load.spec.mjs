// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A page picked while the first load is still running (ticket APS-Conecta/IntraVox#111): by a
// menu click or a change of the address's hash, with the first load held at its page list or
// at its first page, it is the page left open once the held request ends.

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
			let pending = 0
			page.on('request', (request) => { if (request.url().includes('/apps/intravox/api/')) pending++ })
			for (const event of ['requestfinished', 'requestfailed']) {
				page.on(event, (request) => { if (request.url().includes('/apps/intravox/api/')) pending-- })
			}
			await page.goto(path)
			await expect.poll(() => Boolean(release)).toBe(true)

			await pick(page)
			const picked = page.getByRole('heading', { level: 1, name: heading })
			await expect(picked).toBeVisible()

			await release()
			// Two frames let the app act on an answer before the count of requests in flight is read.
			const frames = () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
			await expect.poll(async () => { await frames(); return pending }).toBe(0)
			await expect(picked).toBeVisible()
		})
	}
}
