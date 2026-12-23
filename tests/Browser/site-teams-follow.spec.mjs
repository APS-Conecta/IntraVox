// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command on renamed and removed teams (ticket APS-Conecta/IntraVox#39, spec
// APS-Conecta/IntraVox#34 «The site command»): a second run whose facts rename a team (same
// id) renames its page and menu entry; a team missing from the facts loses its entry while its
// page and the page's files stay; the entries an editor added survive in their place. The
// jefatura edits the menu through the app's API from her own session. The seed's ids are its
// own, so no other spec's Team page is renamed.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { basicAuth } from './support/dav.mjs'
import { BASE, importSeed, occ, SEAM } from './support/instance.mjs'
import { openGroup, teamLink } from './support/menu.mjs'

const FACTS = `${SEAM}/support/seeds/site-teams-follow/facts.json`
const CHANGED = `${SEAM}/support/seeds/site-teams-follow/facts-changed.json`

const NAVIGATION_API = '/index.php/apps/intravox/api/navigation'
const REMOVED_FILE = `${BASE}/remote.php/dav/files/${ADMIN.uid}/IntraVox/es/page-equipo-951/inventario.txt`
const dav = { Authorization: basicAuth(ADMIN) }

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	// The loose «Inicio» the instance needs to count as set up; the teams are the command's.
	importSeed('site-inicio')
	occ(['intravox:site', FACTS])
})

/** An entry as an editor adds it to the menu. */
const editorEntry = (id, title) => ({ id, title, url: 'https://example.org/', children: [] })

const titles = (entries) => entries.map((entry) => entry.title)

test('a renamed team renames its page and entry, a removed one only leaves the menu', async ({ page, browser, request }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const navigation = async () => (await (await page.request.get(NAVIGATION_API, { headers })).json()).navigation
	const save = async (data) => {
		const saved = await page.request.post(NAVIGATION_API, { headers, data })
		expect(saved.status(), await saved.text()).toBe(200)
	}
	const file = await request.put(REMOVED_FILE, { headers: dav, data: 'Inventario de la bodega' })
	expect(file.ok()).toBe(true)

	const before = await navigation()
	try {
		const edited = structuredClone(before)
		const equipos = edited.items.find((entry) => entry.id === 'site-equipos')
		equipos.children.unshift(editorEntry('nav_turnos', 'Turnos'))
		equipos.children.find((entry) => entry.id === 'site-equipos-sector').children.unshift(editorEntry('nav_mapa', 'Mapa de sectores'))
		await save(edited)

		occ(['intravox:site', CHANGED])

		const after = (await navigation()).items.find((entry) => entry.id === 'site-equipos')
		expect(titles(after.children)).toEqual(['Turnos', 'Sectores'])
		expect(titles(after.children[1].children)).toEqual(['Mapa de sectores', 'Sector Oriente'])

		const staff = await browser.newPage()
		await login(staff, accounts.staff, '/apps/intravox/#page-inicio')
		await openGroup(staff, 'Sectores')
		await expect(teamLink(staff, 'Sector Oriente')).toBeVisible()
		await expect(teamLink(staff, 'Sector Poniente')).toHaveCount(0)
		await expect(teamLink(staff, 'Bodega')).toHaveCount(0)
		await teamLink(staff, 'Sector Oriente').click()
		await expect(staff.getByRole('heading', { level: 1, name: 'Sector Oriente' })).toBeVisible()

		await staff.goto('/apps/intravox/#page-equipo-951')
		await expect(staff.getByRole('heading', { level: 1, name: 'Bodega' })).toBeVisible()
		await staff.close()
		const kept = await request.get(REMOVED_FILE, { headers: dav })
		expect(await kept.text()).toBe('Inventario de la bodega')
	} finally {
		// The menu as it was, so a re-run on the same instance starts without the editor's entries.
		await save(before)
	}
})
