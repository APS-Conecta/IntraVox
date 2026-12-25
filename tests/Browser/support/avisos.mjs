// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// An aviso as a person posts it: through the app's API from their own session, or from the
// «Aviso» template in the page's own dialog.

import { expect } from '@playwright/test'
import { ADMIN, sessionHeaders } from './accounts.mjs'
import { basicAuth } from './dav.mjs'
import { BASE } from './instance.mjs'

export const PAGES_API = '/index.php/apps/intravox/api/pages'

/** A page id unique to this run, so a later create never meets an earlier test's page file (or its lock). */
let pageCount = 0
const runPageId = () => `aviso-${Date.now()}-${pageCount++}`

/** Creates a page titled $title under $parentPath as the signed-in person, $fields added to it; answers the created page. */
export async function createAviso(page, headers, title, parentPath, fields = {}) {
	const response = await page.request.post(PAGES_API, {
		headers,
		data: { id: runPageId(), title, parentPath, layout: { rows: [] }, ...fields },
	})
	expect(response.status(), await response.text()).toBe(201)
	return await response.json()
}

/** Sets the modification time of the page $path (under the language folder) to $seconds. */
export async function modifiedAt(request, path, seconds) {
	const url = `${BASE}/remote.php/dav/files/${ADMIN.uid}/IntraVox/es/${path}/${path.split('/').pop()}.json`
	const headers = { Authorization: basicAuth(ADMIN) }
	const content = await (await request.get(url, { headers })).body()
	const written = await request.put(url, { headers: { ...headers, 'X-OC-Mtime': String(seconds) }, data: content })
	expect(written.ok()).toBe(true)
}

/** Deletes each of $urls (the app's API) as the admin, who alone may delete pages. */
export async function deleteAsAdmin(browser, urls) {
	const context = await browser.newContext()
	const page = await context.newPage()
	const headers = await sessionHeaders(page, ADMIN)
	for (const url of urls) {
		const response = await page.request.delete(url, { headers })
		expect(response.status(), await response.text()).toBe(200)
	}
	await context.close()
}

/** Opens the dialog that creates a page under the open one. */
export async function newPageDialog(page) {
	await page.getByRole('button', { name: 'Acciones' }).click()
	await page.getByRole('menuitem', { name: 'Página nueva' }).click()
	return page.getByRole('dialog')
}

/** Writes an aviso from the «Aviso» template under the open page, as a person does; answers its uniqueId. */
export async function avisoFromTemplate(page, title) {
	const dialog = await newPageDialog(page)
	await dialog.getByRole('tab', { name: 'A partir de una plantilla' }).click()
	await dialog.locator('.template-preview-card', { hasText: 'Aviso' }).click()
	await dialog.locator('#template-page-title').fill(title)
	const answered = page.waitForResponse((response) => response.url().includes('/api/pages/from-template') && response.request().method() === 'POST')
	await dialog.getByRole('button', { name: 'Crear', exact: true }).click()
	return (await (await answered).json()).page.uniqueId
}
