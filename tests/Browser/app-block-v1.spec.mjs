// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app block beyond V2 (ticket IntraVox#48, spec IntraVox#34 «App block»): a widget with
// only the V1 item API (core's «recommended files») shows its items, a public share shows no block and makes
// no widget call, and a widget slower than the request's time limit hides its block while
// the rest of the page is already there.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { createLanguageShare } from './support/dav.mjs'
import { blockTitled, favorite, requestToken } from './support/favorites.mjs'
import { unanswered } from './support/requests.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
	importSeed('app-block-v1')
	importSeed('app-block')
})

const PAGE_ID = 'page-app-block-v1'
const PAGE = `/index.php/apps/intravox/p/${PAGE_ID}`
const PAGE_TEXT = 'Texto propio de la página V1'
const V1_TITLE = 'Tus archivos recomendados'
const OWN_FILES = ['reco-v1-a.txt', 'reco-v1-b.txt', 'reco-v1-c.txt', 'reco-v1-d.txt']

test('a widget with only the V1 item API shows its items', async ({ page }) => {
	await login(page, accounts.staff, PAGE)
	// The account's own files, the newest ones, are what the widget recommends.
	const requesttoken = await requestToken(page)
	for (const name of OWN_FILES) await favorite(page, requesttoken, name)
	await page.reload()

	// Four files for the block's default count of three; each opens its file.
	const items = blockTitled(page, V1_TITLE).locator('li')
	await expect(items).toHaveCount(3)
	await expect(items.locator('a')).toHaveCount(3)
	const shown = await items.locator('.app-block-item-title').allTextContents()
	expect(OWN_FILES).toEqual(expect.arrayContaining(shown))
	await expectWcag21Aa(page)
})

test('a public share shows no app block and makes no widget call', async ({ page, request }) => {
	const calls = []
	page.on('request', (sent) => { if (sent.url().includes('/api/app-block/')) calls.push(sent.url()) })
	const token = await createLanguageShare(request)
	await page.goto(`/index.php/apps/intravox/s/${token}#${PAGE_ID}`)

	await expect(page.getByText(PAGE_TEXT)).toBeVisible()
	// A block asks once the page is idle, after its own chunk loads: judge the absence only
	// when nothing is left in flight.
	await page.waitForLoadState('networkidle')
	await expect(page.locator('.app-block-widget')).toHaveCount(0)
	// A section of app blocks alone has nothing to show here, so it hides.
	await page.goto(`/index.php/apps/intravox/s/${token}#page-app-block-sections`)
	await expect(page.getByRole('heading', { name: 'Sección final' })).toBeVisible()
	await expect(page.getByText('Línea de la sección sin bloques visibles.')).toBeHidden()
	expect(calls).toEqual([])
})

test('a widget slower than the limit hides its block and holds up nothing else', async ({ page }) => {
	await login(page, accounts.staff)
	// The test double of a slow app: the recommendations block's request is never answered.
	await unanswered(page, '**/api/app-block/recommendations*')
	const givenUp = page.waitForEvent('requestfailed', {
		predicate: (sent) => sent.url().includes('/api/app-block/recommendations'),
		timeout: 30_000,
	})
	await page.goto(PAGE)

	// The page and the other block are there while the slow one is still waiting.
	await expect(page.getByText(PAGE_TEXT)).toBeVisible()
	await expect(blockTitled(page, 'Tus archivos favoritos')).toBeVisible()
	await givenUp
	await expect(blockTitled(page, V1_TITLE)).toHaveCount(0)
	await expect(page.locator('.app-block-widget')).toHaveCount(1)
})

test('a widget that answers inside the limit still shows its block', async ({ page }) => {
	await login(page, accounts.staff)
	// The test double of a slow but answering app: 8 of the block's 10 seconds.
	await page.route('**/api/app-block/recommendations*', (route) => {
		setTimeout(() => route.fulfill({ json: { items: [{ subtitle: '', title: 'Respuesta tardía', link: '', iconUrl: '' }] } }), 8000)
	})
	await page.goto(PAGE)

	await expect(blockTitled(page, V1_TITLE).locator('li')).toHaveText('Respuesta tardía', { timeout: 30_000 })
})
