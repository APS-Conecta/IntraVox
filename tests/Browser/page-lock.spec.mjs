// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Page picks and edit locks whose requests end out of order (ticket APS-Conecta/IntraVox#116):
// the last picked page stays open, and the lock indicator shows the open page's lock.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { PAGES_API } from './support/avisos.mjs'
import { FACTS } from './support/inicio.mjs'
import { importSeed, occ } from './support/instance.mjs'
import { hold, watchApi } from './support/requests.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

const SECTOR = 'page-equipo-12'
const lockRequest = (id) => new RegExp(`/apps/intravox/api/pages/${id}/lock$`)
const ayuda = (page) => page.locator('a.nav-link', { hasText: 'Ayuda' })
const ayudaId = async (page) => (await ayuda(page).getAttribute('href')).slice(1)
const heading = (page, name) => page.getByRole('heading', { level: 1, name })
const editButton = (page) => page.getByRole('button', { name: 'Editar página', exact: true })
const indicator = (page) => page.locator('.page-lock-indicator')
const pick = (page, id) => page.evaluate((hash) => { window.location.hash = hash }, id)

/** The locks the admin holds in a test, released whether or not it passed. */
const adminLocks = []
let admin

/** The admin takes the edit lock of page $id. */
async function lockAsAdmin(browser, id) {
	if (!admin) {
		const page = await (await browser.newContext()).newPage()
		admin = { page, headers: await sessionHeaders(page, ADMIN) }
	}
	const response = await admin.page.request.post(`${PAGES_API}/${id}/lock`, { headers: admin.headers })
	expect(response.status(), await response.text()).toBe(200)
	adminLocks.push(id)
}

test.afterEach(async () => {
	for (const id of adminLocks.splice(0)) {
		const response = await admin.page.request.delete(`${PAGES_API}/${id}/lock`, { headers: admin.headers })
		expect(response.status(), await response.text()).toBe(200)
	}
})

test.afterAll(async () => {
	await admin?.page.context().close()
})

test('two picks while leaving edit mode keep the last one and its lock, the first release answering last', async ({ page, browser }) => {
	const settled = watchApi(page)
	await login(page, accounts.jefatura, '/apps/intravox/')
	await expect(editButton(page)).toBeVisible()
	const home = await page.evaluate(() => window.location.hash)
	const help = await ayudaId(page)
	// Both targets opened once, so picking them again shows them from the app's cache.
	await pick(page, SECTOR)
	await expect(heading(page, 'Sector Norte')).toBeVisible()
	await pick(page, help)
	await expect(heading(page, 'Ayuda')).toBeVisible()
	await pick(page, home)
	await expect(heading(page, 'Ayuda')).toHaveCount(0)
	await settled()
	await lockAsAdmin(browser, help)

	await editButton(page).click()
	await expect(page.locator('.page-title-input')).toBeVisible()
	const release = await hold(page, lockRequest('[^/]+'), 'DELETE')
	await pick(page, SECTOR)
	await release.requested()
	await pick(page, help)
	await expect(heading(page, 'Ayuda')).toBeVisible()
	await expect(indicator(page)).toBeVisible()

	await release.release()
	await settled()
	await expect(heading(page, 'Ayuda')).toBeVisible()
	await expect(indicator(page)).toBeVisible()
})

test('a lock read that answers after another pick shows no lock on the open page', async ({ page, browser }) => {
	const settled = watchApi(page)
	await login(page, accounts.staff, '/apps/intravox/')
	await expect(ayuda(page)).toBeVisible()
	await settled()
	const help = await ayudaId(page)
	await lockAsAdmin(browser, help)

	const read = await hold(page, lockRequest(help), 'GET')
	await ayuda(page).click()
	await read.requested()
	await pick(page, SECTOR)
	await expect(heading(page, 'Sector Norte')).toBeVisible()

	await read.release()
	await settled()
	await expect(indicator(page)).toHaveCount(0)
	// The control: the page the lock is on does show it.
	await ayuda(page).click()
	await expect(indicator(page)).toBeVisible()
})

test('a refused edit lock that answers after another pick shows no lock on the open page', async ({ page, browser }) => {
	const settled = watchApi(page)
	await login(page, accounts.jefatura, '/apps/intravox/')
	await expect(ayuda(page)).toBeVisible()
	await settled()
	const help = await ayudaId(page)
	await ayuda(page).click()
	await expect(heading(page, 'Ayuda')).toBeVisible()
	await settled()
	// Taken after the page was read, so its edit button is still there to press.
	await lockAsAdmin(browser, help)

	const refusal = await hold(page, lockRequest(help), 'POST')
	await editButton(page).click()
	await refusal.requested()
	await pick(page, SECTOR)
	await expect(heading(page, 'Sector Norte')).toBeVisible()
	await settled(1)

	await refusal.release()
	await settled()
	await expect(indicator(page)).toHaveCount(0)
	await expect(editButton(page)).toBeEnabled()
})
