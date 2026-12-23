// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// An aviso as a person posts it, through the app's API from their own session.

import { expect } from '@playwright/test'

export const PAGES_API = '/index.php/apps/intravox/api/pages'

/** A page id unique to this run, so a later create never meets an earlier test's page file (or its lock). */
let pageCount = 0
const runPageId = () => `aviso-${Date.now()}-${pageCount++}`

/** Creates a page titled $title under $parentPath as the signed-in person; answers the created page. */
export async function createAviso(page, headers, title, parentPath) {
	const response = await page.request.post(PAGES_API, {
		headers,
		data: { id: runPageId(), title, parentPath, layout: { rows: [] } },
	})
	expect(response.status(), await response.text()).toBe(201)
	return await response.json()
}
