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
import { ADMIN, accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { notificationsOf, ocsHeaders } from './support/dav.mjs'
import { editInicio, FACTS, MORE_APPS, newTile, readInicio, restoreInicio } from './support/inicio.mjs'
import { BASE, importSeed, occ } from './support/instance.mjs'

const WAITING = 'Hay un nuevo Inicio disponible'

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
	occ(['intravox:site', MORE_APPS])

	await login(page, accounts.staff, '/apps/intravox/#page-inicio')
	await expect(newTile(page)).toBeVisible()
})

test('an edited «Inicio» survives a run with new facts and the administrators are told once', async ({ page, browser, request }) => {
	occ(['intravox:site', MORE_APPS])
	const written = await readInicio(request)
	try {
		await editInicio(page)
		// Notifications an earlier run left, and the version it was told about.
		await request.delete(`${BASE}/ocs/v2.php/apps/notifications/api/v2/notifications`, { headers: ocsHeaders(ADMIN) })
		occ(['config:app:delete', 'intravox', 'inicio_offered'])

		// The run at the top of this test put the facts with one more app on the page, so the first facts are the new version.
		occ(['intravox:site', FACTS])
		occ(['intravox:site', FACTS])

		const staff = await browser.newPage()
		await login(staff, accounts.staff, '/apps/intravox/#page-inicio')
		await expect(heading(staff, 'Nuestro Inicio')).toBeVisible()
		// The edited page keeps the tile the first facts, now waiting, do not have.
		await expect(newTile(staff)).toBeVisible()
		await staff.close()

		const [notification, ...rest] = await waiting(request)
		expect(rest).toEqual([])
		expect(notification.link).toContain('/settings/admin/intravox')
	} finally {
		await restoreInicio(request, written)
	}
})
