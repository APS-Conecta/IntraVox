// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command on upgrade (ticket APS-Conecta/IntraVox#42, spec APS-Conecta/IntraVox#34
// «The site command»): a run replaces «Inicio» while it is what the command last wrote; an
// «Inicio» an editor changed survives a run with new facts, and each administrator is told
// once that a new one waits. The jefatura edits through the app's API from her own session.
// Afterwards the command's own file is put back byte for byte, so the page is untouched
// again for a re-run on the same instance.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { basicAuth, notificationsOf, ocsHeaders } from './support/dav.mjs'
import { BASE, importSeed, occ, SEAM } from './support/instance.mjs'

/** The establishment as the site-inicio seed names it, and the same one renamed: a new «Inicio». */
const FACTS = `${SEAM}/support/seeds/site-inicio/facts.json`
const RENAMED = `${SEAM}/support/seeds/site-upgrade/facts-renamed.json`

const INICIO_FILE = `${BASE}/remote.php/dav/files/admin/IntraVox/es/inicio/inicio.json`
const INICIO_API = '/index.php/apps/intravox/api/pages/page-inicio'
const WAITING = 'Hay un nuevo Inicio disponible'
const dav = { Authorization: basicAuth(ADMIN) }

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	// The loose «Inicio» the instance needs to count as set up.
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

const waiting = async (request) => (await notificationsOf(request, ADMIN)).filter((n) => n.subject === WAITING)

const heading = (page, name) => page.getByRole('heading', { level: 2, name })

test('a run with new facts replaces an untouched «Inicio»', async ({ page }) => {
	occ(['intravox:site', RENAMED])

	await login(page, accounts.staff, '/apps/intravox/#page-inicio')
	await expect(heading(page, 'CESFAM Pozo Almonte')).toBeVisible()
})

test('an edited «Inicio» survives a run with new facts and the administrators are told once', async ({ page, browser, request }) => {
	occ(['intravox:site', RENAMED])
	const written = await (await request.get(INICIO_FILE, { headers: dav })).body()
	try {
		const headers = await sessionHeaders(page, accounts.jefatura)
		const inicio = await (await page.request.get(INICIO_API, { headers })).json()
		inicio.layout.rows[0].widgets[0].content = 'Nuestro Inicio'
		const saved = await page.request.put(INICIO_API, { headers, data: inicio })
		expect(saved.status(), await saved.text()).toBe(200)
		// Notifications an earlier run left, and the version it was told about.
		await request.delete(`${BASE}/ocs/v2.php/apps/notifications/api/v2/notifications`, { headers: ocsHeaders(ADMIN) })
		occ(['config:app:delete', 'intravox', 'inicio_offered'])

		// The run at the top of this test put the renamed facts on the page, so the first facts are the new version.
		occ(['intravox:site', FACTS])
		occ(['intravox:site', FACTS])

		const staff = await browser.newPage()
		await login(staff, accounts.staff, '/apps/intravox/#page-inicio')
		await expect(heading(staff, 'Nuestro Inicio')).toBeVisible()
		await expect(heading(staff, 'SUR Chanavayita')).toHaveCount(0)
		await staff.close()

		const [notification, ...rest] = await waiting(request)
		expect(rest).toEqual([])
		expect(notification.link).toContain('/apps/intravox/p/page-inicio')
	} finally {
		const restored = await request.put(INICIO_FILE, { headers: dav, data: written })
		expect(restored.ok()).toBe(true)
		occ(['intravox:site', FACTS])
	}
})
