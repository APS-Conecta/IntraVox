// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The menu as the specs drive it: the site command's «Equipos», the menu read and saved
// through the API, and a rewritten menu.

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

/** Serves the menu to $page as $change returns it. */
export const rewriteNavigation = (page, change) => page.route('**/apps/intravox/api/navigation', async (route) => {
	const response = await route.fetch()
	const body = await response.json()
	await route.fulfill({ response, json: { ...body, navigation: change(body.navigation) } })
})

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
