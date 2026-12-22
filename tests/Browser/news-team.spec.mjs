// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The news widget's team label (ticket IntraVox#50, spec IntraVox#34 «News widget: team
// label»): each aviso the widget lists over «Avisos» carries the name of the folder
// directly under the source it came from («Sector Norte», «Establecimiento»); an item
// directly in the source carries none. The label is visible text inside the item's link,
// so a screen reader reads it with the title.
//
// The seed also imports the seam's baseline seed: a language serves nothing until it has
// a homepage (FolderContext::hasRealContent), and the baseline seed's «home» folder is
// the Spanish homepage. The page with the news widget opens by its hash deep link
// (#<uniqueId>, the form NewsItem's itemUrl navigates by); a /p/<uniqueId> URL renders
// the page's server-side title but the app selects the page from the hash, not the URL.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { expectAvisoTeam } from './support/news.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
	importSeed('news-team')
})

/** The page with the news widget over «Avisos», opened by the app's hash deep link. */
const WIDGET_PAGE = '/index.php/apps/intravox#news-team-page'

test('the news widget over «Avisos» shows each aviso with its team label', async ({ page }) => {
	await login(page, accounts.staff, WIDGET_PAGE)

	// The widget loads on its own after the page renders; its item titles are the
	// state the labels hang from, so waiting for one waits for the load.
	await expectAvisoTeam(page, 'Mantención de la red de agua', 'Sector Norte')

	await expectAvisoTeam(page, 'Vacunación contra la influenza', 'Establecimiento')

	// The label is part of the item link's accessible name: a screen reader reads
	// it with the title (and nothing hides it from the accessibility tree).
	await expect(page.getByRole('link', { name: /Sector Norte.*Mantención de la red de agua/ })).toBeVisible()
	await expect(page.getByRole('link', { name: /Establecimiento.*Vacunación contra la influenza/ })).toBeVisible()

	// The items that sit directly in the source (the «Establecimiento» and «Sector Norte»
	// pages) show no label. Scoped by title, so news seeded elsewhere does not count.
	for (const title of ['Establecimiento', 'Sector Norte']) {
		const direct = page.locator('.news-item').filter({ has: page.getByRole('heading', { name: title, exact: true }) })
		await expect(direct).toHaveCount(1)
		await expect(direct.locator('.news-item-team')).toHaveCount(0)
	}

	await expectWcag21Aa(page)
})
