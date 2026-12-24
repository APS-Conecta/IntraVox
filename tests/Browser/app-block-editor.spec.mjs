// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app block's editor (ticket IntraVox#49, spec IntraVox#34 «App block»): an editor adds a
// «Bloque de aplicación» from the widget picker with the keyboard alone, picks a registered
// dashboard widget by its title, sets a title and an item count, saves, and the viewer sees
// the block's items. The picker, the editor dialog and the page editor with the block on it
// pass the axe gate.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { BASE, importSeed, occ } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { blockTitled, favorite, requestToken, STAFF_FILES } from './support/favorites.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
	importSeed('app-block-editor')
	// The list comes from core's manager, not the Dashboard app.
	occ(['app:disable', 'dashboard'])
})

const PAGE = '/index.php/apps/intravox/p/page-app-block-editor'
const BLOCK_TITLE = 'Mis favoritos del equipo'
const TALL = { width: 1280, height: 2000 }

/** Tabs until $locator holds the focus: the element is reachable with the keyboard alone. */
async function tabTo(page, locator) {
	await expect(locator).toBeVisible()
	for (let i = 0; i < 300; i++) {
		if (await locator.evaluate((el) => el === document.activeElement)) return
		await page.keyboard.press('Tab')
	}
	throw new Error(`the keyboard never reached ${locator}`)
}

async function press(page, locator) {
	await tabTo(page, locator)
	await page.keyboard.press('Enter')
}

async function savePage(page) {
	const saved = page.waitForResponse((r) => r.request().method() === 'PUT' && r.url().includes('/api/pages/page-app-block-editor'))
	await press(page, page.getByRole('button', { name: 'Guardar cambios' }))
	expect((await saved).ok(), 'saving the page').toBe(true)
}

/** Leaving edit mode releases the page's lock, so the next test finds the page free. */
async function leaveEditMode(page) {
	await press(page, page.getByRole('button', { name: 'Cancelar edición' }))
	await expect(page.getByRole('button', { name: 'Editar página', exact: true })).toBeEnabled()
}

/** Picks «Bloque de aplicación» in the open picker; answers the block's editor, which opens. */
async function addAppBlock(page, picker) {
	await press(page, picker.getByRole('button', { name: 'Bloque de aplicación' }))
	const dialog = page.getByRole('dialog', { name: 'Bloque de aplicación' })
	await expect(dialog).toBeVisible()
	return dialog
}

/** Opens the widget picker of the page's first column, in edit mode, with the keyboard. */
async function openPicker(page) {
	await press(page, page.getByRole('button', { name: 'Editar página', exact: true }))
	await press(page, page.locator('.column-add-widget').getByRole('button', { name: 'Añadir widget' }))
	return page.getByRole('dialog', { name: 'Añadir widget' })
}

test('an editor adds an app block with the keyboard and the viewer sees its items', async ({ page, browser }) => {
	await login(page, accounts.jefatura, PAGE)
	const picker = await openPicker(page)
	const card = picker.getByRole('button', { name: 'Bloque de aplicación' })
	await expect(card).toBeVisible()
	await expectWcag21Aa(page, '[role="dialog"]')
	const dialog = await addAppBlock(page, picker)
	const widget = dialog.getByRole('combobox', { name: 'Widget' })
	await tabTo(page, widget)
	await page.keyboard.press('ArrowDown')
	// Every registered widget is listed by its title, V2 and V1 alike.
	const options = page.getByRole('option')
	await expect(options.filter({ hasText: 'Archivos favoritos' })).toHaveCount(1)
	await expect(options.filter({ hasText: 'Archivos recomendados' })).toHaveCount(1)
	await page.keyboard.type('favoritos')
	await expect(options).toHaveCount(1)
	await page.keyboard.press('Enter')
	await tabTo(page, dialog.getByRole('textbox', { name: 'Título del widget (opcional)' }))
	await page.keyboard.type(BLOCK_TITLE)
	await tabTo(page, dialog.getByRole('spinbutton', { name: 'Número de elementos' }))
	await page.keyboard.press('Control+a')
	await page.keyboard.type('2')
	await expectWcag21Aa(page, '[role="dialog"]')
	await press(page, dialog.getByRole('button', { name: 'Guardar', exact: true }))
	await expect(dialog).toHaveCount(0)
	// The whole page in edit mode, with the publication toggle in both states: its name is the
	// visible status, and what a click does stays as its description. axe judges the contrast
	// only of what the viewport shows, so the viewport holds the page down to «Insertar fila».
	await page.setViewportSize(TALL)
	const published = page.getByRole('button', { name: 'Publicado', exact: true })
	await expect(published).toHaveAttribute('title', 'Publicada — haz clic para despublicar')
	await expectWcag21Aa(page)
	await press(page, published)
	const draft = page.getByRole('button', { name: 'Borrador', exact: true })
	await expect(draft).toHaveAttribute('title', 'Borrador — haz clic para publicar')
	await expectWcag21Aa(page)
	// Back to published, which the viewer below reads.
	await press(page, draft)

	await savePage(page)

	const viewer = await (await browser.newContext({ baseURL: BASE, locale: 'es-CL' })).newPage()
	// A browser that gives no idle period: only a callback with a deadline ever runs.
	await viewer.addInitScript(() => {
		window.requestIdleCallback = (callback, options) => {
			if (options?.timeout) setTimeout(() => callback({ didTimeout: true, timeRemaining: () => 0 }), options.timeout)
			return 0
		}
	})
	await login(viewer, accounts.staff, PAGE)
	const shown = blockTitled(viewer, BLOCK_TITLE).locator('ul.app-block-list > li')
	const requesttoken = await requestToken(viewer)
	for (const name of STAFF_FILES) await favorite(viewer, requesttoken, name)
	await viewer.reload()
	await expect(shown).toHaveCount(2, { timeout: 20_000 })
	const titles = await shown.locator('.app-block-item-title').allTextContents()
	expect(STAFF_FILES).toEqual(expect.arrayContaining(titles))

	// The saved block's editor opens with its settings; an emptied count reads as three.
	await press(page, page.getByRole('button', { name: 'Editar página', exact: true }))
	await press(page, page.locator('.widget-wrapper').filter({ hasText: BLOCK_TITLE }).getByRole('button', { name: 'Editar widget' }))
	await expect(dialog.getByText('Archivos favoritos')).toBeVisible()
	await expect(dialog.getByRole('textbox', { name: 'Título del widget (opcional)' })).toHaveValue(BLOCK_TITLE)
	const count = dialog.getByRole('spinbutton', { name: 'Número de elementos' })
	await expect(count).toHaveValue('2')
	await tabTo(page, count)
	await page.keyboard.press('Control+a')
	await page.keyboard.press('Delete')
	await press(page, dialog.getByRole('button', { name: 'Guardar', exact: true }))
	await savePage(page)
	await viewer.reload()
	await expect(shown).toHaveCount(3, { timeout: 20_000 })
	await viewer.context().close()
})

test('a widget list that cannot load says so in the editor', async ({ page }) => {
	await login(page, accounts.jefatura, PAGE)
	await page.route(/\/api\/app-block(\?|$)/, (route) => route.abort())
	const dialog = await addAppBlock(page, await openPicker(page))
	await expect(dialog.getByText('No se pudo cargar la lista de widgets.')).toBeVisible()
	await press(page, dialog.getByRole('button', { name: 'Cancelar' }))
	await leaveEditMode(page)
})

test('the header row and a side column open the app block editor too', async ({ page }) => {
	await login(page, accounts.jefatura, PAGE)
	await press(page, page.getByRole('button', { name: 'Editar página', exact: true }))
	for (const [add, area] of [['Fila de encabezado', '.header-row-editor'], ['Añadir columna izquierda', '.side-column-left']]) {
		await press(page, page.getByRole('button', { name: add, exact: true }))
		await press(page, page.locator(area).getByRole('button', { name: 'Añadir widget' }))
		const dialog = await addAppBlock(page, page.getByRole('dialog', { name: 'Añadir widget' }))
		await press(page, dialog.getByRole('button', { name: 'Cancelar' }))
		await expect(dialog).toHaveCount(0)
	}
	await leaveEditMode(page)
})

test('the widget list is for signed-in accounts only', async ({ request }) => {
	const response = await request.get(`${BASE}/index.php/apps/intravox/api/app-block`, { headers: { 'OCS-APIRequest': 'true' } })
	expect(response.status()).toBe(401)
})
