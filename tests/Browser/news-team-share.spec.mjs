// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The news widget's team label on a public share (ticket IntraVox#61, spec IntraVox#34):
// the share endpoint builds its own items, so it must give each aviso the same label the
// logged-in widget shows (news-team.spec.mjs) — the folder directly under «Avisos» —
// and none to an item directly in «Avisos». The share covers the Spanish language folder,
// created through the OCS API as the instance's admin (the setup an editor does in Files).

import { test, expect } from '@playwright/test'
import { ensureSampleAccounts } from './support/accounts.mjs'
import { BASE, importSeed } from './support/instance.mjs'
import { basicAuth } from './support/dav.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
	importSeed('news-team')
})

/** The public link of the Spanish language folder, made through the OCS share API as admin. */
async function createLanguageShare(request) {
	const response = await request.post(`${BASE}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`, {
		headers: { Authorization: basicAuth({ uid: 'admin', password: 'admin' }), 'OCS-APIRequest': 'true' },
		form: { path: '/IntraVox/es', shareType: 3, permissions: 1 },
	})
	expect(response.ok()).toBe(true)
	return (await response.json()).ocs.data.token
}

test('the news widget on a public share shows each aviso with its team label', async ({ page, request }) => {
	const token = await createLanguageShare(request)
	await page.goto(`/index.php/apps/intravox/s/${token}#news-team-page`)

	const norte = page.locator('.news-item').filter({ hasText: 'Mantención de la red de agua' })
	await expect(norte.getByRole('heading', { name: 'Mantención de la red de agua' })).toBeVisible()
	await expect(norte.locator('.news-item-team')).toHaveText('Sector Norte')

	const establecimiento = page.locator('.news-item').filter({ hasText: 'Vacunación contra la influenza' })
	await expect(establecimiento.getByRole('heading', { name: 'Vacunación contra la influenza' })).toBeVisible()
	await expect(establecimiento.locator('.news-item-team')).toHaveText('Establecimiento')

	// An item directly in «Avisos» (the «Sector Norte» page itself) shows no label.
	const direct = page.locator('.news-item').filter({ has: page.getByRole('heading', { name: 'Sector Norte', exact: true }) })
	await expect(direct).toHaveCount(1)
	await expect(direct.locator('.news-item-team')).toHaveCount(0)
})
