// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command's «Inicio» as the specs drive it: the facts that write it, the jefatura's
// edit through the app's API, and the restore of the command's own file.

import { expect } from '@playwright/test'
import { accounts, ADMIN, sessionHeaders } from './accounts.mjs'
import { basicAuth } from './dav.mjs'
import { BASE, occ, SEAM } from './instance.mjs'

/** The sample facts of the site-inicio seed, and the same with one more app, Farmacia: a new «Inicio». */
export const FACTS = `${SEAM}/support/seeds/site-inicio/facts.json`
export const MORE_APPS = `${SEAM}/support/seeds/site-upgrade/facts-more-apps.json`

/** The accesos tile only MORE_APPS' «Inicio» has. */
export const newTile = (page) => page.getByRole('navigation', { name: 'Accesos a las aplicaciones' }).getByRole('link', { name: 'Farmacia' })

export const INICIO_API = '/index.php/apps/intravox/api/pages/page-inicio'
export const INICIO_FILE = `${BASE}/remote.php/dav/files/admin/IntraVox/es/inicio/inicio.json`
const dav = { Authorization: basicAuth(ADMIN) }

/** «Inicio» is open, told by the tab's title: the heading reads «Inicio» until any first page loads. */
export const expectInicioOpen = (page) => expect(page).toHaveTitle('Inicio - Inicio')

/** The bytes of «Inicio»'s page file, to put back with restoreInicio(). */
export async function readInicio(request) {
	const response = await request.get(INICIO_FILE, { headers: dav })
	expect(response.status()).toBe(200)
	return response.body()
}

/** The jefatura saves «Inicio» with her own heading over the avisos, from her own session on $page; answers the session's headers. */
export async function editInicio(page) {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const inicio = await (await page.request.get(INICIO_API, { headers })).json()
	inicio.layout.rows.flatMap((row) => row.widgets).findLast((widget) => widget.type === 'heading').content = 'Nuestro Inicio'
	const saved = await page.request.put(INICIO_API, { headers, data: inicio })
	expect(saved.status(), await saved.text()).toBe(200)
	return headers
}

/** Puts $written back byte for byte and runs the command with the first facts, so «Inicio» is untouched again. */
export async function restoreInicio(request, written) {
	// A request of the page still in flight can hold the file's lock for a moment (423).
	await expect(async () => {
		const restored = await request.put(INICIO_FILE, { headers: dav, data: written })
		expect(restored.status(), await restored.text()).toBeLessThan(300)
	}).toPass({ timeout: 60_000 })
	occ(['intravox:site', FACTS])
}
