// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app block's details (ticket IntraVox#47, spec IntraVox#34 «App block»): a widget
// with no items shows its own empty text, the block ends in «Abrir …» to the widget's
// URL, and it shows at most the count the block's config chooses.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { favorite, requestToken } from './support/favorites.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
	importSeed('app-block')
})

const APP_BLOCK_PAGE = '/index.php/apps/intravox/p/page-app-block'

/** The Files favorites widget's own title, in the account's Spanish. */
const OPEN_LINK = 'Abrir Archivos favoritos'

test('a widget with no items shows its empty text and «Abrir …» opens the app', async ({ page }) => {
	await login(page, accounts.newcomer)
	const ghostAnswered = page.waitForResponse((r) => r.url().includes('/api/app-block/not-a-registered-widget'), { timeout: 30_000 })
	await page.goto(APP_BLOCK_PAGE)
	await ghostAnswered

	// The seed's two favorites blocks show; the block nothing registers stays hidden.
	const blocks = page.locator('.app-block-widget')
	await expect(blocks).toHaveCount(2)
	await expect(blocks.getByText('No hay favoritos')).toHaveCount(2)
	await expect(blocks.locator('li')).toHaveCount(0)
	await expect(blocks.getByRole('link', { name: OPEN_LINK })).toHaveCount(2)
	await expectWcag21Aa(page)

	await blocks.first().getByRole('link', { name: OPEN_LINK }).click()
	await expect(page).toHaveURL(/\/apps\/files\/favorites/)
})

test('a block with a count of 2 shows 2 items and ends in «Abrir …»', async ({ page }) => {
	await login(page, accounts.staff, APP_BLOCK_PAGE)
	const requesttoken = await requestToken(page)
	for (const name of ['plan-staff-a.txt', 'plan-staff-b.txt', 'plan-staff-c.txt']) await favorite(page, requesttoken, name)
	await page.reload()

	// The seed's untitled block is the one with a count of 2.
	const untitled = page.locator('.app-block-widget').filter({ hasNot: page.locator('.app-block-title') })
	await expect(untitled.locator('li')).toHaveCount(2)
	await expect(untitled.getByRole('link', { name: OPEN_LINK })).toBeVisible()
	await expect(untitled.getByText('No hay favoritos')).toHaveCount(0)
	await expectWcag21Aa(page)
})

test('a widget with no items and no empty text of its own still ends in «Abrir …»', async ({ page }) => {
	await login(page, accounts.staff)
	// The instance's widgets all word their empty state; one that does not is stubbed.
	await page.route('**/api/app-block/files-favorites*', (route) => route.fulfill({
		json: { items: [], emptyText: '', title: 'Archivos favoritos', url: APP_BLOCK_PAGE },
	}))
	await page.goto(APP_BLOCK_PAGE)

	const blocks = page.locator('.app-block-widget')
	await expect(blocks.getByRole('link', { name: OPEN_LINK })).toHaveCount(2)
	await expect(blocks.locator('li, p')).toHaveCount(0)
})
