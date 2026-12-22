// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app is called «Inicio» for Spanish staff (ticket IntraVox#74): in the top menu and in
// the browser tab's title. The sample accounts' language is Spanish (support/accounts.mjs).

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
})

test('the top menu entry and the tab title read «Inicio»', async ({ page }) => {
	await login(page, accounts.staff, '/index.php/apps/intravox/p/page-sample')

	// Nextcloud 34's app menu names the open app on its button.
	await expect(page.getByRole('navigation', { name: 'Aplicaciones' }).getByRole('button', { name: /actualmente en Inicio$/ })).toBeVisible()
	await expect(page.getByRole('heading', { level: 1, name: 'Página de ejemplo', exact: true })).toBeVisible()
	await expect.poll(() => page.title()).toContain('Inicio')
	expect(await page.title()).not.toContain('IntraVox')
})
