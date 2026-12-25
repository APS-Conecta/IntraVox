// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app block (ticket IntraVox#46, spec IntraVox#34 «App block»): a page's app block
// shows the viewer's own items from an installed app's dashboard widget through core's
// OCP\Dashboard\IManager — with the Dashboard app disabled, which is this ticket's
// criterion — loads on its own request after the page renders, and hides when the widget
// id is registered nowhere or serves nothing. V1 widgets, public shares and the time
// limit are app-block-v1.spec.mjs; the empty text, «Abrir …» and the count display
// app-block-details.spec.mjs; the editor picker app-block-editor.spec.mjs.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed, occ } from './support/instance.mjs'
import { AXE_VIEWPORT, expectWcag21Aa } from './support/axe.mjs'
import { blockTitled, favorite, requestToken, STAFF_FILES } from './support/favorites.mjs'
import { watchApi } from './support/requests.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	// A language serves pages only once it has a homepage (FolderContext's
	// hasRealContent): the seam's own seed provides it, and importing it here keeps
	// this spec green whether it runs before or after sample-page.spec.mjs.
	importSeed('sample-page')
	importSeed('app-block')
	// The criterion: the widget items come from core's manager, not the Dashboard app.
	occ(['app:disable', 'dashboard'])
})

/** The seeded page, opened by its uniqueId. */
const APP_BLOCK_PAGE = '/index.php/apps/intravox/p/page-app-block'

/** The seeded app block's widget: the Files app's favorites (OCA\Files\Dashboard\FavoriteWidget, a V2 widget). */
const FAVORITES_TITLE = 'Tus archivos favoritos'

/** The seeded block whose widget id nothing registers: it must never reach the page. */
const GHOST_TITLE = 'Bloque fantasma'

/** Each account's own favorite files: four, so the block's default count of three is what caps the list. */
const OWN_FILES = {
	[accounts.jefatura.uid]: ['acta-jefatura-a.txt', 'acta-jefatura-b.txt', 'acta-jefatura-c.txt', 'acta-jefatura-d.txt'],
	[accounts.staff.uid]: STAFF_FILES,
}

for (const account of [accounts.jefatura, accounts.staff]) {
	test(`the app block shows ${account.uid}'s own widget items`, async ({ page }) => {
		// The login lands on the block's page itself: a login redirect can land on
		// Nextcloud's own 404 (the default app it targets may be off), a page that
		// carries no request token to write with.
		await login(page, account, APP_BLOCK_PAGE)
		const requesttoken = await requestToken(page)
		for (const name of OWN_FILES[account.uid]) await favorite(page, requesttoken, name)
		// The block reads the widget's items as the page loads: bring the page back
		// with the account's own favorites in place.
		await page.reload()

		await expect(page.getByRole('heading', { name: FAVORITES_TITLE })).toBeVisible({ timeout: 20_000 })
		// The seed carries a second, untitled block for the same widget, so the list
		// under test is the one inside the titled block.
		const items = blockTitled(page, FAVORITES_TITLE)
			.locator('ul.app-block-list > li')
		await expect(items).toHaveCount(3)
		// Every item is one of this account's own files, and each opens its link.
		const shown = (await items.locator('.app-block-item-title').allTextContents()).sort()
		expect(OWN_FILES[account.uid]).toEqual(expect.arrayContaining(shown))
		await expect(items.locator('a')).toHaveCount(3)
		await expect(items.locator('img')).toHaveCount(3)
		// The other account's items are nowhere on the page.
		const other = account === accounts.jefatura ? accounts.staff : accounts.jefatura
		await expect(page.locator('#content')).not.toContainText(OWN_FILES[other.uid][0])
		if (account === accounts.staff) {
			// The seed's untitled block shows the same widget with its own count: a
		// block without a title renders its items with no heading, capped at that
		// count (2) rather than the default (3).
			const untitled = page.locator('.app-block-widget').filter({ hasNot: page.locator('.app-block-title') })
			await expect(untitled.locator('li')).toHaveCount(2)
			await expect(untitled.locator('h3')).toHaveCount(0)
		} else {
			// An editor's page header: the button is named by the text it shows.
			await expect(page.getByRole('button', { name: 'Editar página', exact: true })).toBeVisible()
		}
		await page.setViewportSize(AXE_VIEWPORT)
		await expectWcag21Aa(page)
	})
}

test('a widget id nothing registers renders no block', async ({ page }) => {
	await login(page, accounts.staff, APP_BLOCK_PAGE)
	const requesttoken = await requestToken(page)
	// Re-favorite one of the account's own files: the page's app blocks each load
	// on their own request, and this settles the favorites state the blocks read.
	await favorite(page, requesttoken, OWN_FILES[accounts.staff.uid][0])
	// The page's app blocks each load on their own request: wait for the ghost's own
	// answer before judging its absence, so a late render is caught.
	const ghostAnswered = page.waitForResponse((r) => r.url().includes('/api/app-block/not-a-registered-widget'), { timeout: 30_000 })
	// The block reads the widget's items as the page loads: bring the page back
	// with the account's own favorites in place.
	await page.reload()
	await ghostAnswered
	await expect(page.getByText(GHOST_TITLE)).toHaveCount(0)
})

/** A message as long as Talk's can be: many lines in any block, its last words far past the second. */
const LONG_SUBTITLE = `${'Recuerden la reunión de coordinación de mañana. '.repeat(20)}Nos vemos en la sala dos.`

/** An address with no space to break at, wider than the block. */
const UNBROKEN_SUBTITLE = `https://ejemplo.cl/${'a'.repeat(400)}`

/** How many lines tall the element is shown. */
const linesShown = (locator) => locator.evaluate((el) => Math.round(el.getBoundingClientRect().height / parseFloat(getComputedStyle(el).lineHeight)))

test('an item renders with or without its link, icon and subtitle, a long subtitle in two lines', async ({ page }) => {
	await login(page, accounts.staff, APP_BLOCK_PAGE)
	// The instance's widget always answers full items; a widget may answer a
	// sparse one, and the block must render it as plain text, not an empty frame.
	// The stub is the request the instance cannot serve, answered in its place.
	await page.route('**/api/app-block/files-favorites*', async (route) => {
		await route.fulfill({
			json: {
				items: [
					{ subtitle: 'un subtítulo de prueba', title: 'Elemento con todo', link: APP_BLOCK_PAGE, iconUrl: '/index.php/apps/intravox/img/app.svg' },
					{ subtitle: '', title: 'Elemento escueto', link: '', iconUrl: '' },
					{ subtitle: '', title: 'Elemento con icono', link: '', iconUrl: '/index.php/apps/intravox/img/app.svg' },
					{ subtitle: LONG_SUBTITLE, title: 'Mensaje largo', link: '', iconUrl: '' },
					{ subtitle: UNBROKEN_SUBTITLE, title: 'Dirección larga', link: '', iconUrl: '' },
				],
			},
		})
	})
	await page.reload()
	const block = blockTitled(page, FAVORITES_TITLE)
	await expect(block.locator('li')).toHaveCount(5)
	// An icon without a link is shown all the same.
	const iconOnly = block.locator('li').filter({ hasText: 'Elemento con icono' })
	await expect(iconOnly.locator('img')).toHaveCount(1)
	await expect(iconOnly.locator('a')).toHaveCount(0)
	// The full item carries its link, its icon and its subtitle.
	await expect(block.locator('li').filter({ hasText: 'Elemento con todo' }).locator('a img, a, .app-block-item-subtitle')).toHaveCount(3)
	const subtitleOf = (title) => block.locator('li').filter({ hasText: title }).locator('.app-block-item-subtitle')
	await expect(subtitleOf('Elemento con todo')).toHaveText('un subtítulo de prueba')
	expect(await linesShown(subtitleOf('Elemento con todo'))).toBe(1)
	// A long subtitle takes two lines, and its title holds the text they leave out.
	for (const [title, subtitle] of [['Mensaje largo', LONG_SUBTITLE], ['Dirección larga', UNBROKEN_SUBTITLE]]) {
		await expect.soft(subtitleOf(title)).toHaveAttribute('title', subtitle)
		expect.soft(await linesShown(subtitleOf(title)), title).toBe(2)
	}
	// An answer with no widget URL draws no «Abrir …».
	await expect(block.getByRole('link', { name: /^Abrir/ })).toHaveCount(0)
	// The sparse item is plain text: no link, no icon, no subtitle.
	await expect(block.locator('li').filter({ hasText: 'Elemento escueto' }).locator('a, img, .app-block-item-subtitle')).toHaveCount(0)
})

test('a section hides only when app blocks are all it has below and none of them shows', async ({ page }) => {
	await login(page, accounts.staff)
	const settled = watchApi(page)
	const answered = page.waitForResponse((r) => r.url().includes('/api/app-block/not-a-registered-widget'), { timeout: 30_000 })
	await page.goto('/index.php/apps/intravox/#page-app-block-sections')
	await answered
	await settled()

	const sections = page.locator('.page-viewer').getByRole('heading', { level: 2 })
	await expect(sections).toHaveText(['Sección con un texto', 'Sección con su contenido', 'Sección final'])
	await expect(page.getByText('Línea de la sección sin bloques visibles.')).toBeHidden()
})

test('a block whose request fails renders no block', async ({ page }) => {
	await login(page, accounts.staff, APP_BLOCK_PAGE)
	// The instance's widget always answers; an app the viewer cannot reach does not,
	// and a block that cannot load stays hidden, so «Inicio» never shows an error
	// or an empty frame (spec IntraVox#34, story 8). The abort is that failed
	// request, in the stub's place.
	await page.route('**/api/app-block/files-favorites*', (route) => route.abort())
	// The absence check waits on the block's own failed request, a named state
	// rather than a fixed timeout: the count is judged only once the block had its
	// chance to load and lost it.
	const blockFailed = page.waitForEvent('requestfailed', (request) => request.url().includes('/api/app-block/files-favorites'))
	await page.reload()
	await blockFailed
	await expect(page.locator('.app-block-widget')).toHaveCount(0)
})

test('a block never keeps the items of the page left behind', async ({ page }) => {
	await login(page, accounts.staff, APP_BLOCK_PAGE)
	const stubTitle = 'Elemento de la primera página'
	await page.route('**/api/app-block/files-favorites*', (route) => route.fulfill({
		json: { items: [{ subtitle: '', title: stubTitle, link: '', iconUrl: '' }] },
	}))
	await page.reload()
	const firstBlock = page.getByRole('heading', { name: FAVORITES_TITLE })
	const firstItem = page.getByText(stubTitle).first()
	const secondText = page.getByText('Texto propio de la segunda página')
	const go = (id) => page.evaluate((hash) => { window.location.hash = hash }, id)

	await expect(firstItem).toBeVisible({ timeout: 20_000 })
	await go('page-app-block-second')
	await expect(secondText).toBeVisible()
	await go('page-app-block')
	await expect(firstBlock).toBeVisible()
	await expect(firstItem).toBeVisible()
	// Both pages are cached by now, so this one is swapped in place with no loading
	// state: the block at the same position must still ask for its own widget.
	await go('page-app-block-second')
	await expect(secondText).toBeVisible()
	await expect(page.getByText(stubTitle)).toHaveCount(0)
})
