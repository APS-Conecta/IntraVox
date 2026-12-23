// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site header (ticket APS-Conecta/IntraVox#44, spec APS-Conecta/IntraVox#34 «Site header»
// and «Accessibility»): until the site command runs the app has no header; after it every
// sample page shows the establishment's name, its «comuna · servicio de salud» line and the
// menu, inside the app's one banner landmark, with `aria-current` on the current page and
// `aria-expanded` on «Equipos». The other looks of the menu (mobile, mega menu, public
// share) are walked once each.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { createLanguageShare } from './support/dav.mjs'
import { FACTS } from './support/inicio.mjs'
import { importSeed, occ } from './support/instance.mjs'
import { openGroup, teamLink } from './support/menu.mjs'

const APP = '/index.php/apps/intravox/'

/** Each sample page: its uniqueId, its title, and the menu entry that is current on it (a top-level name, or a team under its kind). */
const PAGES = [
	['page-inicio', 'Inicio', 'Inicio'],
	['page-equipo-12', 'Sector Norte', 'Sector Norte', 'Sectores'],
	['page-equipo-30', 'Programa Cardiovascular', 'Programa Cardiovascular', 'Programas'],
	['page-equipo-41', 'Farmacia', 'Farmacia', 'Unidades'],
	['page-avisos', 'Avisos', 'Avisos'],
	['page-protocolos', 'Protocolos y normativa', 'Protocolos y normativa'],
	['page-directorio', 'Directorio del personal', 'Directorio'],
	['page-ayuda', 'Ayuda', 'Ayuda'],
]

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	// The command writes the pages and the menu before anyone opens the app, which caches the
	// menu; the test starts from an install with no header by deleting that one value.
	occ(['intravox:site', FACTS])
	occ(['config:app:delete', 'intravox', 'site_header'])
})

test('the site command puts the header and the menu on every page', async ({ page, browser, request }) => {
	const app = page.locator('#intravox-app')
	const banner = app.getByRole('banner')
	const menu = app.getByRole('navigation', { name: 'Menú principal' })
	const current = menu.locator('[aria-current="page"]')
	const equipos = menu.getByRole('link', { name: 'Equipos' })

	// Nextcloud keeps app config cached for a few seconds after occ writes it: reload until
	// the page shows what occ left.
	const reloadUntilBanners = (count) => expect(async () => {
		await page.reload()
		await expect(menu).toBeVisible()
		await expect(banner).toHaveCount(count, { timeout: 1000 })
	}).toPass({ timeout: 30_000 })

	await login(page, accounts.staff, APP)
	await reloadUntilBanners(0)
	await expect(app.locator('.intravox-site-header')).toHaveCount(0)

	occ(['intravox:site', FACTS])
	await reloadUntilBanners(1)
	for (const [id, title, entry, kind] of PAGES) {
		await page.goto(`${APP}#${id}`)
		await expect(page.getByRole('heading', { level: 1, name: title, exact: true })).toBeVisible()
		await expect(banner).toHaveCount(1)
		await expect(banner.getByText('SUR Chanavayita', { exact: true })).toBeVisible()
		await expect(banner.getByText('Iquique · Servicio de Salud Tarapacá', { exact: true })).toBeVisible()
		await expect(banner.getByRole('navigation', { name: 'Menú principal' })).toBeVisible()
		await expect(equipos).toHaveAttribute('aria-expanded', 'false')
		if (kind) {
			await openGroup(page, kind)
			await expect(equipos).toHaveAttribute('aria-expanded', 'true')
			await expect(teamLink(page, entry)).toHaveAttribute('aria-current', 'page')
		} else {
			await expect(menu.getByRole('link', { name: entry, exact: true })).toHaveAttribute('aria-current', 'page')
		}
		await expect(current).toHaveCount(1)
		await expectWcag21Aa(page)
		// Away from the menu, which closes what the pointer opened.
		await page.mouse.move(0, 700)
		await expect(equipos).toHaveAttribute('aria-expanded', 'false')
	}

	await page.setViewportSize({ width: 400, height: 800 })
	await page.goto(`${APP}#page-avisos`)
	await expect(banner.getByText('SUR Chanavayita', { exact: true })).toBeVisible()
	await expectWcag21Aa(page)
	await menu.locator('.mobile-nav button').first().click()
	await expect(page.locator('.action-button[aria-current="page"]')).toHaveText('Avisos')
	const action = (name) => page.locator('.action-button', { hasText: new RegExp(`^\\s*${name}\\s*$`) })
	await expect(action('Equipos')).toHaveAttribute('aria-expanded', 'false')
	await expect(action('Ayuda')).toBeVisible()
	await expect(action('Ayuda')).not.toHaveAttribute('aria-expanded', /.*/)
	await action('Equipos').click()
	await expect(action('Equipos')).toHaveAttribute('aria-expanded', 'true')
	await expect(action('Sectores')).toHaveAttribute('aria-expanded', 'false')
	await page.keyboard.press('Escape')
	await page.setViewportSize({ width: 1280, height: 720 })

	await page.route('**/apps/intravox/api/navigation', async (route) => {
		const response = await route.fetch()
		const body = await response.json()
		await route.fulfill({ response, json: { ...body, navigation: { ...body.navigation, type: 'megamenu' } } })
	})
	await page.goto(`${APP}#page-equipo-12`)
	await page.reload()
	const trigger = menu.locator('a.megamenu-trigger', { hasText: 'Equipos' })
	await expect(trigger).toHaveAttribute('aria-expanded', 'false')
	await trigger.hover()
	await expect(trigger).toHaveAttribute('aria-expanded', 'true')
	await expect(menu.getByRole('link', { name: 'Sector Norte', exact: true })).toHaveAttribute('aria-current', 'page')
	await expect(current).toHaveCount(1)

	const anonymous = await browser.newContext()
	const share = await anonymous.newPage()
	await share.goto(`${APP}s/${await createLanguageShare(request)}#page-avisos`)
	const shared = share.getByRole('navigation', { name: 'Menú principal' })
	await expect(shared.getByRole('link', { name: 'Avisos', exact: true })).toHaveAttribute('aria-current', 'page')
	await expect(share.locator('.intravox-site-header')).toHaveCount(0)
	await anonymous.close()
})
