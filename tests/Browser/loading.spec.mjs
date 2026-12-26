// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The shared loading screen (ticket IntraVox#202, spec APS-Conecta/.github#117): with the app's
// scripts blocked, each page that mounts the app shows aps-common's startup screen at once and its
// failure line only after 20 s; with them, the app replaces it. A wait is the shared spinner, named
// by what it waits for, with no text on screen; a busy button keeps its label, is disabled and has
// the small spinner as its icon.

import { test, expect } from '@playwright/test'
import { accounts, ADMIN, ensureSampleAccounts, login } from './support/accounts.mjs'
import { createLanguageShare } from './support/dav.mjs'
import { importSeed, occ, writeSeedPage } from './support/instance.mjs'

const APP = '/index.php/apps/intravox/'
const PAGE = `${APP}p/page-esperas`
const ADMIN_SECTION = '/index.php/settings/admin/intravox'
const APP_SCRIPTS = '**/intravox/js/**'
const FEED = '**/apps/intravox/api/feed/**'

const FAILURE = '«Inicio» no se pudo cargar. Recarga la página y, si sigue igual, avisa al administrador.'
const FAILURE_MS = 20_000

/** The waits of the sample page's blocks: each block, and its spinner's label. */
const BLOCKS = [
	[{ type: 'news', sourcePageId: 'page-esperas' }, 'Cargando noticias …'],
	[{ type: 'calendar', calendarIds: ['1'] }, 'Cargando eventos …'],
	[{ type: 'people', selectionMode: 'manual', selectedUsers: [accounts.staff.uid] }, 'Cargando …'],
	[{ type: 'feed', sourceType: 'rss', feedUrl: 'https://example.org/muestra.xml' }, 'Cargando la fuente …'],
	[{ type: 'photo-story', config: { folderPath: '/' } }, 'Cargando fotos'],
	[{ type: 'file-story', config: { folderPath: '/' } }, 'Cargando documentos'],
]

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', ADMIN.uid, 'core', 'lang', 'es'])
	// Nextcloud's welcome wizard would cover the settings page.
	occ(['user:setting', ADMIN.uid, 'firstrunwizard', 'show', '999.0.0'])
	importSeed('sample-page')
	const widgets = BLOCKS.map(([widget], i) => ({ id: `block-${i}`, column: 1, order: i + 1, ...widget }))
	writeSeedPage('loading', { uniqueId: 'page-esperas', title: 'Esperas de muestra', layout: { rows: [{ id: 'row-1', columns: 1, widgets }] } })
	importSeed('loading')
})

/** Leaves every request for $url unanswered, so the app keeps waiting. */
const unanswered = (page, url) => page.route(url, () => {})

/** $scope shows the shared spinner named $label, its ring of 32 px (an icon of 38), and no wait's text. */
async function expectSpinner(scope, label) {
	await expect(scope.getByRole('img', { name: label, exact: true }).locator('svg')).toHaveAttribute('width', '38')
	await expect(scope.getByText(/^\s*Cargando/).filter({ visible: true })).toHaveCount(0)
}

/** $ring is in the middle of $area. */
async function expectCentred(ring, area) {
	const middle = async (locator) => {
		const { x, y, width, height } = await locator.boundingBox()
		return [x + width / 2, y + height / 2]
	}
	const [[x, y], [areaX, areaY]] = [await middle(ring), await middle(area)]
	expect(Math.max(Math.abs(x - areaX), Math.abs(y - areaY)), 'pixels off the middle').toBeLessThan(8)
}

/** $button works: disabled, its label $label kept, the 20 px spinner as its icon. */
async function expectBusy(button, label) {
	await expect(button).toBeDisabled()
	await expect(button).toHaveText(label, { useInnerText: true })
	await expect(button.locator('.loading-icon svg')).toHaveAttribute('width', '20')
}

/** Each page that mounts the app: who opens it, its address, its mount point and what the started app shows. */
const STARTS = {
	'the intranet': { account: accounts.staff, address: () => PAGE, mount: '#app-intravox', started: '#intravox-main-content', fills: true },
	'a public share': { address: async (request) => `${APP}s/${await createLanguageShare(request)}#page-esperas`, mount: '#app-intravox', started: '.public-content', fills: true },
	'the administration page': { account: ADMIN, address: () => ADMIN_SECTION, mount: '#intravox-admin-settings', started: '.tab-navigation' },
}

for (const [what, { account, address, mount, started, fills }] of Object.entries(STARTS)) {
	test(`${what} starts on the shared startup screen, and says so when the app does not start`, async ({ page, request }) => {
		if (account) await login(page, account)
		const url = await address(request)
		const screen = page.locator(`${mount} > .aps-startup`)
		const line = screen.getByText(FAILURE, { exact: true })

		await page.route(APP_SCRIPTS, (route) => route.abort())
		const opened = Date.now()
		await page.goto(url, { waitUntil: 'domcontentloaded' })
		const ring = screen.locator('.icon-loading[role=status]')
		await expect(ring).toBeVisible()
		await expect(line).toBeHidden()
		if (fills) {
			const area = await page.locator(mount).boundingBox()
			expect(area.width * area.height / (page.viewportSize().width * page.viewportSize().height), 'the part of the window the app area takes').toBeGreaterThan(0.8)
			await expectCentred(ring, page.locator(mount))
		}
		await expect(line).toBeVisible({ timeout: FAILURE_MS + 10_000 })
		expect(Date.now() - opened).toBeGreaterThanOrEqual(FAILURE_MS)

		await page.unroute(APP_SCRIPTS)
		await page.goto('about:blank')
		await page.goto(url)
		await expect(page.locator(mount).locator(started).first()).toBeVisible()
		await expect(screen).toHaveCount(0)
		await expect(page.getByText(FAILURE)).toHaveCount(0)
	})
}

test('the page, its blocks and its panels wait with the shared spinner', async ({ page, request, browser }) => {
	await login(page, accounts.jefatura)
	await unanswered(page, /\/apps\/intravox\/api\/(news|calendar|people|feed|photo-story|file-story|templates|pages\/tree|pages\/[^/]+\/(metadata|versions))\b/)
	const content = page.locator('#content')

	await test.step('the page', async () => {
		await page.route('**/apps/intravox/api/pages', () => {})
		await page.goto(PAGE)
		const wait = page.locator('.app-content-wrapper > .loading')
		await expectSpinner(wait, 'Cargando …')
		await expectCentred(wait.locator('svg'), wait)
		await page.unroute('**/apps/intravox/api/pages')
	})

	await test.step('its blocks', async () => {
		await page.goto(PAGE)
		for (const [, label] of BLOCKS) await expectSpinner(content, label)
	})

	await test.step('its panels', async () => {
		await page.getByRole('button', { name: 'Estructura de páginas' }).click()
		await expectSpinner(page.locator('.page-tree-panel'), 'Cargando la estructura de páginas …')
		await page.getByRole('button', { name: 'Detalles', exact: true }).click()
		await expectSpinner(page.locator('.app-sidebar'), 'Cargando propiedades …')
	})

	await test.step('the new page dialog', async () => {
		await page.locator('.header-right').getByRole('button', { name: 'Acciones' }).click()
		await page.getByRole('menuitem', { name: 'Página nueva' }).click()
		await page.getByRole('tab', { name: 'A partir de una plantilla' }).click()
		await expectSpinner(page.getByRole('tabpanel', { name: 'A partir de una plantilla' }), 'Cargando plantillas …')
	})

	await test.step('a public share', async () => {
		// Spanish as the suite sets it: Nextcloud reads es-CL, the seam's locale, from a file with few of the app's texts.
		const anonymous = await browser.newContext({ locale: 'es' })
		const share = await anonymous.newPage()
		await unanswered(share, '**/apps/intravox/api/share/*/page/*')
		await share.goto(`${APP}s/${await createLanguageShare(request)}#page-esperas`)
		await expectSpinner(share.locator('.public-loading'), 'Cargando …')
		await anonymous.close()
	})
})

test('a feed that refreshes waits with the shared spinner', async ({ page }) => {
	await login(page, accounts.staff)
	await page.route(FEED, (route) => route.fulfill({ json: { feeds: { 0: { items: [{ title: 'Noticia de muestra' }], fetchedAt: Math.floor(Date.now() / 1000) } } } }))
	await page.goto(PAGE)
	const feed = page.locator('.feed-widget')
	const refresh = feed.getByRole('button', { name: 'Actualizar' })
	await expect(refresh).toBeVisible()
	await expect(feed.locator('.loading-icon')).toHaveCount(0)

	await unanswered(page, FEED)
	await refresh.click()
	await expectSpinner(feed, 'Cargando la fuente …')
})

test('the administration page waits with the shared spinner, and its busy buttons keep their label', async ({ page }) => {
	await login(page, ADMIN)
	await unanswered(page, /\/apps\/intravox\/api\/(settings\/video-domains|admin\/shares|import|export\/language\/)/)
	await page.goto(ADMIN_SECTION)
	const section = page.locator('#intravox-admin-settings')

	await test.step('saving', async () => {
		const label = 'Guardar la configuración de vídeo'
		const save = section.getByRole('button', { name: label })
		await expect(save).toBeEnabled()
		await expect(save.locator('.loading-icon')).toHaveCount(0)
		await save.click()
		await expectBusy(save, label)
	})

	await test.step('a tab that loads', async () => {
		await section.locator('.tab-navigation').getByRole('button', { name: 'Compartiendo' }).click()
		await expectSpinner(section, 'Cargando comparticiones …')
	})

	await test.step('an export, whose progress bar keeps its step', async () => {
		await section.locator('.tab-navigation').getByRole('button', { name: 'Importar/exportar' }).click()
		await section.locator('.sub-tab-navigation').getByRole('button', { name: 'Exportar' }).click()
		await section.locator('#export-language').selectOption('es')
		const label = 'Descargar exportación'
		const download = section.getByRole('button', { name: label })
		await download.click()
		await expectBusy(download, label)
		await expect(section.locator('.export-progress')).toContainText('Preparando la exportación …')
	})

	await test.step('an import from Confluence', async () => {
		await section.locator('.sub-tab-navigation').getByRole('button', { name: 'Confluence' }).click()
		await section.locator('.confluence-import input[type=file]').setInputFiles({ name: 'muestra.zip', mimeType: 'application/zip', buffer: Buffer.from('muestra') })
		const start = section.locator('.confluence-import .btn-primary')
		const label = (await start.innerText()).trim()
		await start.click()
		await expectBusy(start, label)
	})
})
