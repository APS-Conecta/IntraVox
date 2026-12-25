// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app block's details (ticket IntraVox#47, spec IntraVox#34 «App block»): a widget
// with no items shows its own empty text, the block ends in «Abrir …» to the widget's
// URL, and it shows at most the count the block's config chooses. The widget's own buttons
// (ticket IntraVox#103) are links between the items and «Abrir …».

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
	// The widget declares one button of its own: Files' «More favorites».
	const more = blocks.getByRole('link', { name: 'Más favoritos', exact: true })
	await expect(more).toHaveCount(2)
	await expect(more.first()).toHaveAttribute('href', /\/apps\/files\/favorites$/)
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
		json: { items: [], emptyText: '', title: 'Archivos favoritos', url: APP_BLOCK_PAGE, buttons: [] },
	}))
	await page.goto(APP_BLOCK_PAGE)

	const blocks = page.locator('.app-block-widget')
	await expect(blocks.getByRole('link', { name: OPEN_LINK })).toHaveCount(2)
	await expect(blocks.locator('li, p, .app-block-buttons')).toHaveCount(0)
})

test('a widget with nothing but buttons shows them as links, wrapped on a phone', async ({ page }) => {
	await login(page, accounts.staff)
	// The instance's widget declares one button; one with two and nothing else is stubbed.
	const buttons = [
		{ text: 'Pedir días', link: '/index.php/apps/files/favorites' },
		{ text: '<b>Revisar</b> las solicitudes pendientes de mi equipo', link: APP_BLOCK_PAGE },
	]
	await page.route('**/api/app-block/files-favorites*', (route) => route.fulfill({
		json: { items: [], emptyText: '', title: 'Archivos favoritos', url: '', buttons },
	}))
	await page.goto(APP_BLOCK_PAGE)

	const block = page.locator('.app-block-widget').first()
	const links = block.getByRole('link')
	// Another app's text stays text, its markup included.
	await expect(links).toHaveText(buttons.map(({ text }) => text))
	const [ask, review] = buttons.map(({ text }) => block.getByRole('link', { name: text, exact: true }))
	await expect(review).toHaveAttribute('href', APP_BLOCK_PAGE)
	await ask.focus()
	await page.keyboard.press('Tab')
	await expect(review).toBeFocused()

	const box = (locator) => locator.evaluate((el) => el.getBoundingClientRect().toJSON())
	expect((await box(review)).top).toBe((await box(ask)).top)
	await page.setViewportSize({ width: 320, height: 740 })
	await expect.poll(async () => (await box(review)).top >= (await box(ask)).bottom).toBe(true)
	expect((await box(review)).right).toBeLessThanOrEqual((await box(block)).right)
	await expectWcag21Aa(page)

	await ask.click()
	await expect(page).toHaveURL(/\/apps\/files\/favorites/)
})
