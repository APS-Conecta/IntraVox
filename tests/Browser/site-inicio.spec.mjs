// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command's spec (ticket IntraVox#37, spec IntraVox#34 «The site command»): the
// seed is what gestion-aio's welcome step writes today (the loose «Inicio» at the language
// root), the command then writes «Inicio» from the sample establishment facts into its own
// page folder, and the home URL opens it: the title, the establishment's name, the
// «comuna · servicio de salud» line, and the «Bienvenida» banner of the loose page gone.
// The command runs as the admin, whose language the beforeAll sets to Spanish — the
// content language the pages and the homepage pointer land in. Invalid facts are the
// committed facts-missing-servicio seed: the command refuses them naming the field.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, occ, SEAM } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'

/** The facts files the command takes, as the instance mounts the repo. */
const FACTS = `${SEAM}/support/seeds/site-inicio/facts.json`
const FACTS_MISSING_SERVICIO = `${SEAM}/support/seeds/site-inicio/facts-missing-servicio.json`

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
	occ(['intravox:reindex'])
})

test('the home URL opens «Inicio» from its own folder with the establishment\'s name and line', async ({ page }) => {
	await login(page, accounts.staff, '/apps/intravox/')
	await expect(page.getByRole('heading', { level: 1, name: 'Inicio' })).toBeVisible()
	await expect(page.getByRole('heading', { level: 2, name: 'SUR Chanavayita' })).toBeVisible()
	await expect(page.getByText('Iquique · Servicio de Salud Tarapacá')).toBeVisible()
	// The page the command wrote is the one the app serves as the home: its uniqueId
	// is the address the app lands on.
	await expect.poll(() => page.url()).toContain('#page-inicio')
	// The loose «Inicio» the seed imported no longer serves: its «Bienvenida» banner
	// is gone from the home.
	await expect(page.getByRole('heading', { name: 'Bienvenida' })).toHaveCount(0)
	await expectWcag21Aa(page)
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
