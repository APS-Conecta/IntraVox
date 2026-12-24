// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command's team slice (ticket IntraVox#38, spec IntraVox#34 «The site command»):
// with the installer's example teams the menu lists each team under «Equipos» by kind and
// each entry opens its Team page; the private unidad Dirección, declared in the same facts,
// has no entry. The command runs as the admin, whose language the beforeAll sets to Spanish.
// A Team page edited by staff being kept and the other menu entries being untouched are the
// unit suite's (SiteServiceTest), which counts the writes. The pages the command creates are in
// the page list of a language that already has index rows (ticket APS-Conecta/IntraVox#108).

import { readFileSync, rmSync, writeFileSync } from 'node:fs'
import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { PAGES_API } from './support/avisos.mjs'
import { expectTrailFromInicio, menuWithoutInicio } from './support/breadcrumb.mjs'
import { basicAuth } from './support/dav.mjs'
import { BASE, importSeed, occ, SEAM } from './support/instance.mjs'
import { openGroup, teamLink } from './support/menu.mjs'

const FACTS = `${SEAM}/support/seeds/site-teams/facts.json`
const SEED = new URL('./support/seeds/site-teams/', import.meta.url)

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

test('a Team page lists the files of the folder the facts name', async ({ page, request }) => {
	// The staff account's own folder stands for the Team folder the suite mounts there.
	const parent = `${BASE}/remote.php/dav/files/${accounts.staff.uid}/Programas`
	const headers = { Authorization: basicAuth(accounts.staff) }
	expect((await request.fetch(parent, { method: 'MKCOL', headers })).status()).toBe(201)
	try {
		expect((await request.fetch(`${parent}/Cardiovascular`, { method: 'MKCOL', headers })).status()).toBe(201)
		expect((await request.put(`${parent}/Cardiovascular/Control%20de%20presi%C3%B3n.txt`, { headers, data: 'control' })).status()).toBe(201)
		await login(page, accounts.staff, '/apps/intravox/#page-inicio')
		await openGroup(page, 'Programas')
		await teamLink(page, 'Programa Cardiovascular').click()
		await expect(page.getByText('Control de presión')).toBeVisible()
	} finally {
		await request.delete(parent, { headers })
	}
})

test('a private unidad has no menu entry', async ({ page }) => {
	await login(page, accounts.staff, '/apps/intravox/#page-inicio')
	await openGroup(page, 'Unidades')
	await expect(teamLink(page, 'Farmacia')).toBeVisible()
	await expect(teamLink(page, 'Dirección')).toHaveCount(0)
})

test('a Team page\'s breadcrumb starts at «Inicio»', async ({ page, browser }) => {
	const restore = await menuWithoutInicio(browser)
	try {
		await login(page, accounts.staff, '/apps/intravox/#page-equipo-12')
		await expect(page.getByRole('heading', { level: 1, name: 'Sector Norte' })).toBeVisible()
		await expectTrailFromInicio(page, ['Inicio', 'Sector Norte'])
	} finally {
		await restore()
	}
})

test('a team the command just added is in the page list, and «Inicio» is there once', async ({ page }) => {
	const headers = await sessionHeaders(page, accounts.staff)
	const list = async () => {
		const response = await page.request.get(PAGES_API, { headers })
		expect(response.status(), await response.text()).toBe(200)
		return response.json()
	}
	const id = `${Date.now()}`
	const name = `Unidad ${id}`
	const facts = JSON.parse(readFileSync(new URL('facts.json', SEED), 'utf8'))
	facts.teams.push({ id, kind: 'unidad', name, jefatura: `Jefe/a de ${name}` })
	writeFileSync(new URL('facts-added.json', SEED), JSON.stringify(facts))
	try {
		// The loose «Inicio» back and indexed, as on an install that ran reindex before the command.
		importSeed('site-inicio')
		occ(['intravox:reindex'])
		const before = (await list()).find((entry) => entry.uniqueId === 'page-equipo-12')

		occ(['intravox:site', `${SEAM}/support/seeds/site-teams/facts-added.json`])

		const after = await list()
		expect(after.map((entry) => entry.title)).toContain(name)
		expect(after.filter((entry) => entry.title === 'Inicio')).toHaveLength(1)
		// A page the run did not touch does not look just edited.
		expect(after.find((entry) => entry.uniqueId === 'page-equipo-12').modified).toBe(before.modified)
	} finally {
		rmSync(new URL('facts-added.json', SEED))
		// The menu as the other tests expect it.
		occ(['intravox:site', FACTS])
	}
})
