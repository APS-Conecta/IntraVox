// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The «Equipos» menu as the specs of the site command's teams open it.

import { expect } from '@playwright/test'

/** The link of a team in the open menu. */
export const teamLink = (page, name) => page.locator('.dropdown-menu').getByRole('link', { name, exact: true })

/** Opens the «Equipos» menu and unfolds its group $kind, which the menu folds until asked. */
export async function openGroup(page, kind) {
	await page.locator('a.dropdown-trigger', { hasText: 'Equipos' }).hover()
	const header = page.locator('.dropdown-section-header', { hasText: kind })
	await expect(header).toBeVisible()
	if ((await header.locator('xpath=ancestor::div[contains(@class,"dropdown-section")][1]').locator('.dropdown-section-item').count()) === 0) {
		await header.click()
	}
}

const NAVIGATION_API = '/index.php/apps/intravox/api/navigation'

/** The menu as the app's API reads and saves it, on the session $headers hold (accounts.mjs, sessionHeaders()). */
export function menuApi(page, headers) {
	return {
		read: async () => (await (await page.request.get(NAVIGATION_API, { headers })).json()).navigation,
		save: async (navigation) => {
			const saved = await page.request.post(NAVIGATION_API, { headers, data: navigation })
			expect(saved.status(), await saved.text()).toBe(200)
		},
	}
}
