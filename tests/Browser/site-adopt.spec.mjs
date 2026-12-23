// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Adopting a newer «Inicio» (ticket APS-Conecta/IntraVox#43, spec APS-Conecta/IntraVox#34
// «The site command»): while a run has kept an edited «Inicio», the admin settings show
// «Adoptar el nuevo Inicio», which replaces it; the old page stays in the page's versions.
// The jefatura edits through the app's API from her own session. Afterwards a run with the
// first facts replaces the adopted page, so it is untouched again for the specs that follow.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { importSeed, occ, SEAM } from './support/instance.mjs'

/** The establishment as the site-inicio seed names it, and the same one renamed: a new «Inicio». */
const FACTS = `${SEAM}/support/seeds/site-inicio/facts.json`
const RENAMED = `${SEAM}/support/seeds/site-upgrade/facts-renamed.json`

const INICIO_API = '/index.php/apps/intravox/api/pages/page-inicio'
const ADOPT_API = '/index.php/apps/intravox/api/settings/inicio'
const SETTINGS = '/index.php/settings/admin/intravox'

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	// Nextcloud's welcome wizard would cover the settings page.
	occ(['user:setting', 'admin', 'firstrunwizard', 'show', '999.0.0'])
	// The loose «Inicio» the instance needs to count as set up.
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

const adoptButton = (page) => page.getByRole('button', { name: 'Adoptar el nuevo Inicio' })
const heading = (page, name) => page.getByRole('heading', { level: 2, name })

/** The admin settings, once the app has mounted. */
async function openSettings(page) {
	await page.goto(SETTINGS)
	await expect(page.locator('.tab-navigation')).toBeVisible()
}

/** Every stored version of «Inicio», as text. */
async function inicioVersions(page) {
	const { versions } = await (await page.request.get(`${INICIO_API}/versions`)).json()
	return Promise.all(versions.map(async (v) => (await page.request.get(`${INICIO_API}/versions/${v.timestamp}/content`)).text()))
}

test('an administrator adopts the waiting «Inicio» and the old one stays in its versions', async ({ page, browser }) => {
	await login(page, ADMIN)
	await openSettings(page)
	await expect(adoptButton(page)).toHaveCount(0)

	const editor = await browser.newPage()
	const headers = await sessionHeaders(editor, accounts.jefatura)
	const inicio = await (await editor.request.get(INICIO_API, { headers })).json()
	inicio.layout.rows[0].widgets[0].content = 'Nuestro Inicio'
	const saved = await editor.request.put(INICIO_API, { headers, data: inicio })
	expect(saved.status(), await saved.text()).toBe(200)
	occ(['intravox:site', RENAMED])

	const refused = await editor.request.post(ADOPT_API, { headers })
	expect(refused.status(), await refused.text()).toBe(403)

	// Nextcloud keeps app config cached for some seconds, so the web server learns of an occ write late.
	await expect(async () => {
		await openSettings(page)
		await expect(adoptButton(page)).toBeVisible({ timeout: 1000 })
	}).toPass({ timeout: 30_000 })
	// A refused adoption says so and keeps the button.
	await page.route('**/api/settings/inicio', (route) => route.fulfill({ status: 500, json: {} }))
	await adoptButton(page).click()
	await expect(page.getByText('No se pudo adoptar el nuevo «Inicio»')).toBeVisible()
	await page.unroute('**/api/settings/inicio')
	await adoptButton(page).click()
	await expect(page.getByText('Se reemplazó «Inicio»')).toBeVisible()
	await expect(adoptButton(page)).toHaveCount(0)

	expect((await inicioVersions(page)).join('\n')).toContain('Nuestro Inicio')

	const staff = await browser.newPage()
	await login(staff, accounts.staff, '/apps/intravox/#page-inicio')
	await expect(heading(staff, 'CESFAM Pozo Almonte')).toBeVisible()
	await staff.close()
	await editor.close()

	await openSettings(page)
	await expect(adoptButton(page)).toHaveCount(0)

	occ(['intravox:site', FACTS])
})
