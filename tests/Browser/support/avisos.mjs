// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// An aviso as a person posts it: through the app's API from their own session, or from the
// «Aviso» template in the page's own dialog.

import { expect } from '@playwright/test'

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

/** Writes an aviso from the «Aviso» template under the open page, as a person does; answers its uniqueId. */
export async function avisoFromTemplate(page, title) {
	await page.getByRole('button', { name: 'Acciones' }).click()
	await page.getByRole('menuitem', { name: 'Página nueva' }).click()
	const dialog = page.getByRole('dialog')
	await dialog.getByRole('tab', { name: 'A partir de una plantilla' }).click()
	await dialog.locator('.template-preview-card', { hasText: 'Aviso' }).click()
	await dialog.locator('#template-page-title').fill(title)
	const answered = page.waitForResponse((response) => response.url().includes('/api/pages/from-template') && response.request().method() === 'POST')
	await dialog.getByRole('button', { name: 'Crear', exact: true }).click()
	return (await (await answered).json()).page.uniqueId
}
