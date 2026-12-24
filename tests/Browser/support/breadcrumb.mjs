// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The breadcrumb (ticket IntraVox#114): it starts at «Inicio», the homepage, on an install
// whose menu has no entry for it, as the site command's own menu does.

import { expect } from '@playwright/test'
import { ADMIN, sessionHeaders } from './accounts.mjs'
import { menuApi } from './menu.mjs'

/** Takes the entry «Inicio» out of the menu, so it starts as the site command's own does; answers the function that puts it back. */
export async function menuWithoutInicio(browser) {
	const context = await browser.newContext()
	const page = await context.newPage()
	const menu = menuApi(page, await sessionHeaders(page, ADMIN))
	const navigation = await menu.read()
	await menu.save({ ...navigation, items: navigation.items.filter((item) => item.title !== 'Inicio') })
	return async () => {
		await menu.save(navigation)
		await context.close()
	}
}

/** The breadcrumb reads $titles, each but the current page a link, and its first entry opens «Inicio». */
export async function expectTrailFromInicio(page, titles) {
	const crumbs = page.locator('.breadcrumb-link')
	await expect(crumbs).toHaveText(titles)
	await expect(page.locator('.breadcrumb-link[href]')).toHaveCount(titles.length - 1)
	await crumbs.first().click()
	await expect(page.getByRole('heading', { level: 1, name: 'Inicio' })).toBeVisible()
}
