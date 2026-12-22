// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command's team slice (ticket IntraVox#38, spec IntraVox#34 «The site command»):
// with the installer's example teams the menu lists each team under «Equipos» by kind and
// each entry opens its Team page; the private unidad Dirección, declared in the same facts,
// has no entry. The command runs as the admin, whose language the beforeAll sets to Spanish.
// A Team page edited by staff being kept and the other menu entries being untouched are the
// unit suite's (SiteServiceTest), which counts the writes.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, occ, SEAM } from './support/instance.mjs'

const FACTS = `${SEAM}/support/seeds/site-teams/facts.json`

/** The teams the facts declare, under the kind the menu groups them by. The three shared teams (Sector Norte, Programa Cardiovascular, Farmacia) reuse the site-inicio seed's ids, so its page and menu entry are the ones the command finds; the others use unused 9xx ids. */
const MENU = {
	Sectores: ['Sector Norte', 'Sector Sur'],
	Programas: ['Programa Cardiovascular'],
	Unidades: ['SOME', 'Farmacia', 'Vacunatorio', 'OIRS', 'Estadística-REM'],
}

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	// The loose «Inicio» the instance needs to count as set up; the teams are the command's.
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

/** The link of a team in the open menu. */
const teamLink = (page, name) => page.locator('.dropdown-menu').getByRole('link', { name, exact: true })

/** Opens the «Equipos» menu and unfolds its group $kind, which the menu folds until asked. */
async function openGroup(page, kind) {
	await page.locator('a.dropdown-trigger', { hasText: 'Equipos' }).hover()
	const header = page.locator('.dropdown-section-header', { hasText: kind })
	await expect(header).toBeVisible()
	if ((await header.locator('xpath=ancestor::div[contains(@class,"dropdown-section")][1]').locator('.dropdown-section-item').count()) === 0) {
		await header.click()
	}
}

test('the menu lists each team under its kind and each entry opens its page', async ({ page }) => {
	await login(page, accounts.staff, '/apps/intravox/#page-inicio')
	for (const [kind, teams] of Object.entries(MENU)) {
		for (const name of teams) {
			await openGroup(page, kind)
			await teamLink(page, name).click()
			await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
		}
	}
})

test('a private unidad has no menu entry', async ({ page }) => {
	await login(page, accounts.staff, '/apps/intravox/#page-inicio')
	await openGroup(page, 'Unidades')
	await expect(teamLink(page, 'Farmacia')).toBeVisible()
	await expect(teamLink(page, 'Dirección')).toHaveCount(0)
})
