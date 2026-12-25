// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command's first-slice spec (ticket IntraVox#37, spec IntraVox#34 «The site
// command»): the seed is what gestion-aio's welcome step writes today (the loose «Inicio»
// at the language root), and the command writes «Inicio» from the sample establishment
// facts into its own page folder — the page opens at its uniqueId, the address the app
// lands on, with the title, the accesos and «Del establecimiento»; «Tu día» hides where the
// instance has none of its apps. The home URL opens that page and the menu's «Inicio» entry,
// which the seed points at the loose file, opens it too. The command runs as the admin, whose language the beforeAll sets to Spanish —
// the content language the pages land in. Invalid facts are the committed
// facts-missing-servicio seed: the command refuses them naming the field.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { FACTS } from './support/inicio.mjs'
import { importSeed, occ, SEAM } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'

/** A facts file the command refuses, as the instance mounts the repo. */
const FACTS_MISSING_SERVICIO = `${SEAM}/support/seeds/site-inicio/facts-missing-servicio.json`

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

/** The command's page, told from the loose file's by its accesos and its section of the establishment. */
async function expectNewInicio(page) {
	await expect(page.getByRole('heading', { level: 1, name: 'Inicio' })).toBeVisible()
	await expect(page.getByRole('navigation', { name: 'Accesos a las aplicaciones' })).toBeVisible()
	await expect(page.getByRole('heading', { level: 2, name: 'Del establecimiento' })).toBeVisible()
	// The site header names the establishment: the content does not repeat it.
	await expect(page.locator('#intravox-main-content').getByText('SUR Chanavayita')).toHaveCount(0)
}

test('the home URL opens the command\'s «Inicio»', async ({ page }) => {
	await login(page, accounts.staff, '/apps/intravox/')
	await expectNewInicio(page)
	await expectWcag21Aa(page)
})

test('the menu\'s «Inicio» entry opens the command\'s page', async ({ page }) => {
	await login(page, accounts.staff, '/apps/intravox/#page-equipo-12')
	await expect(page.getByRole('heading', { level: 1, name: 'Sector Norte' })).toBeVisible()
	await page.locator('a.nav-link', { hasText: 'Inicio' }).click()
	await expectNewInicio(page)
})

test('invalid facts exit non-zero naming the field', async () => {
	let caught
	try {
		occ(['intravox:site', FACTS_MISSING_SERVICIO])
	} catch (e) {
		caught = e
	}
	expect(caught?.status, 'the command must exit non-zero on a missing field').toBeTruthy()
	expect(caught?.stdout ?? '', 'the error must name the field').toContain('Missing field: establishment.servicio')
})
