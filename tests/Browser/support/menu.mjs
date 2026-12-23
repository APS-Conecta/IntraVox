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
