// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The news widget's fixtures shared by the specs that read its items.

import { expect } from '@playwright/test'

/** The aviso titled $title is listed, once the widget has loaded, with $team as its label. */
export async function expectAvisoTeam(page, title, team) {
	const item = page.locator('.news-item').filter({ hasText: title })
	await expect(item.getByRole('heading', { name: title })).toBeVisible()
	await expect(item.locator('.news-item-team')).toHaveText(team)
}

/** The item titled $title is listed once and carries no team label (it sits directly in the source). */
export async function expectDirectItemWithoutTeam(page, title) {
	const item = page.locator('.news-item').filter({ has: page.getByRole('heading', { name: title, exact: true }) })
	await expect(item).toHaveCount(1)
	await expect(item.locator('.news-item-team')).toHaveCount(0)
}
