// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Page picks and edit locks whose requests end out of order (tickets APS-Conecta/IntraVox#116
// and APS-Conecta/IntraVox#160): the last picked page stays open, the lock indicator shows the
// open page's lock, and a page left while its edit lock is pending neither stays locked nor
// shows why its lock was not given (ticket APS-Conecta/IntraVox#172).

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { avisoFromTemplate, deleteAsAdmin, newPageDialog, PAGES_API } from './support/avisos.mjs'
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
const titleField = (page) => page.locator('.page-title-input')
const indicator = (page) => page.locator('.page-lock-indicator')
// Scoped to the toast: the lock indicator says the same words.
const lockMessage = (page) => page.locator('.toast-error', { hasText: /está editando esta página|No se pudo iniciar la edición/ })
const pick = (page, id) => page.evaluate((hash) => { window.location.hash = hash }, id)

/** The locks the admin holds in a test, released whether or not it passed. */
const adminLocks = []
let admin

/** The admin asks for the edit lock of page $id, answered $status: 200 takes it, 409 refuses it. */
async function lockAsAdmin(browser, id, status = 200) {
	if (!admin) {
		const page = await (await browser.newContext()).newPage()
		admin = { page, headers: await sessionHeaders(page, ADMIN) }
	}
	const response = await admin.page.request.post(`${PAGES_API}/${id}/lock`, { headers: admin.headers })
	if (response.ok()) adminLocks.push(id)
	expect(response.status(), await response.text()).toBe(status)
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
	await expect(titleField(page)).toBeVisible()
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

test('a refused edit lock that answers after another pick shows no lock and no message on the open page', async ({ page, browser }) => {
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
	await expect(lockMessage(page)).toHaveCount(0)
	await expect(indicator(page)).toHaveCount(0)
	await expect(editButton(page)).toBeEnabled()
})

test('an edit lock that fails or is refused says so on the page still open', async ({ page, browser }) => {
	const settled = watchApi(page)
	await login(page, accounts.jefatura, '/apps/intravox/')
	await expect(editButton(page)).toBeVisible()
	await settled()
	const home = await page.evaluate(() => window.location.hash.slice(1))

	const lock = await hold(page, lockRequest(home), 'POST')
	await editButton(page).click()
	await lock.requested()
	await lock.abort()
	await expect(lockMessage(page)).toHaveText(/No se pudo iniciar la edición: /)

	await lockAsAdmin(browser, home)
	await editButton(page).click()
	await expect(lockMessage(page).filter({ hasText: /está editando esta página/ })).toBeVisible()
	await expect(indicator(page)).toBeVisible()
})

// Each case leaves its own page, so a lock one of them fails to free does not reach the other.
for (const [answer, end, left] of [
	['granted', 'release', ayudaId],
	['answered with an error after it was taken', 'fail', () => SECTOR],
]) {
	test(`a page picked while an edit lock is pending opens in read mode with no message and frees the lock, ${answer}`, async ({ page, browser }) => {
		const settled = watchApi(page)
		await login(page, accounts.jefatura, '/apps/intravox/')
		await expect(editButton(page)).toBeVisible()
		await settled()
		const home = await page.evaluate(() => window.location.hash)
		const id = await left(page)
		await pick(page, id)
		await expect(heading(page, 'Inicio')).toHaveCount(0)
		await settled()

		const lock = await hold(page, lockRequest(id), 'POST')
		await editButton(page).click()
		await lock.requested()
		await pick(page, home)
		await expect(heading(page, 'Inicio')).toBeVisible()
		await settled(1)

		await lock[end]()
		await settled()
		await expect(lockMessage(page)).toHaveCount(0)
		await expect(editButton(page)).toBeEnabled()
		await expect(titleField(page)).toHaveCount(0)
		// Refused while the jefatura still holds it.
		await lockAsAdmin(browser, id)
	})
}

test('a second «Editar página» on a page someone came back to keeps its lock', async ({ page, browser }) => {
	const settled = watchApi(page)
	await login(page, accounts.jefatura, '/apps/intravox/')
	await expect(editButton(page)).toBeVisible()
	await settled()
	const home = await page.evaluate(() => window.location.hash)
	const help = await ayudaId(page)
	await pick(page, help)
	await expect(heading(page, 'Ayuda')).toBeVisible()
	await settled()

	const lock = await hold(page, lockRequest(help), 'POST')
	await editButton(page).click()
	await lock.requested()
	await pick(page, home)
	await expect(heading(page, 'Inicio')).toBeVisible()
	await pick(page, help)
	await expect(heading(page, 'Ayuda')).toBeVisible()
	await editButton(page).click()
	await settled(1)

	await lock.release()
	await settled()
	await expect(titleField(page)).toBeVisible()
	await lockAsAdmin(browser, help, 409)

	// Leaving the page frees its lock for the later tests.
	await pick(page, home)
	await expect(heading(page, 'Inicio')).toBeVisible()
	await settled()
})

/** Each way of creating a page titled $title under the open one, answering the new page's id. */
const CREATE = {
	blank: async (page, title) => {
		const dialog = await newPageDialog(page)
		await dialog.locator('#new-page-title').fill(title)
		const answered = page.waitForResponse((response) => /\/api\/pages$/.test(response.url()) && response.request().method() === 'POST')
		await dialog.getByRole('button', { name: 'Crear', exact: true }).click()
		return (await (await answered).json()).uniqueId
	},
	template: avisoFromTemplate,
}

for (const [kind, create] of Object.entries(CREATE)) {
	test(`a new ${kind} page opens in edit mode, named in the address and the tab, and Back leaves it`, async ({ page, browser }) => {
		const settled = watchApi(page)
		const title = `Página nueva ${kind} ${Date.now()}`
		await login(page, accounts.jefatura, '/apps/intravox/')
		await expect(editButton(page)).toBeVisible()
		await settled()
		const id = await create(page, title)
		try {
			await expect(titleField(page)).toHaveValue(title)
			await settled()
			await expect(titleField(page)).toHaveValue(title)
			await expect(page).toHaveURL(new RegExp(`#${id}$`))
			await expect(page).toHaveTitle(new RegExp(title))
			await page.goBack()
			await expect(heading(page, 'Inicio')).toBeVisible()
		} finally {
			await deleteAsAdmin(browser, [`${PAGES_API}/${id}`])
		}
	})
}

test('a pick in flight when a template page is created does not replace it', async ({ page, browser }) => {
	const settled = watchApi(page)
	const title = `Página nueva con otra en camino ${Date.now()}`
	await login(page, accounts.jefatura, '/apps/intravox/')
	await expect(editButton(page)).toBeVisible()
	await settled()
	const reads = []
	page.on('request', (request) => { if (request.method() === 'GET') reads.push(new URL(request.url()).pathname) })
	const creation = await hold(page, /\/apps\/intravox\/api\/pages\/from-template$/, 'POST')
	const picked = await hold(page, new RegExp(`/apps/intravox/api/pages/${SECTOR}$`), 'GET')

	// The clock stands still, so the new page is opened in the millisecond that caches it.
	await page.clock.setFixedTime(new Date())
	const created = avisoFromTemplate(page, title)
	await creation.requested()
	await pick(page, SECTOR)
	await picked.requested()
	await creation.release()
	const id = await created
	try {
		await settled(1)
		// The new page is open while the picked one is still on its way.
		await expect.soft(page.locator('.loading')).toHaveCount(0)
		await picked.release()
		await settled()
		await expect(titleField(page)).toHaveValue(title)
		await expect(page).toHaveURL(new RegExp(`#${id}$`))
		// The creation's answer is the page: nothing fetches it a second time.
		expect(reads.filter((path) => path.endsWith(`/api/pages/${id}`))).toEqual([])
	} finally {
		await deleteAsAdmin(browser, [`${PAGES_API}/${id}`])
	}
})

test('a page picked twice is left with one Back', async ({ page }) => {
	const settled = watchApi(page)
	await login(page, accounts.staff, '/apps/intravox/')
	await expect(heading(page, 'Inicio')).toBeVisible()
	await settled()
	for (let picks = 0; picks < 2; picks++) {
		await ayuda(page).click()
		await expect(heading(page, 'Ayuda')).toBeVisible()
		await settled()
	}
	await page.goBack()
	await expect(heading(page, 'Inicio')).toBeVisible()
})
