// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site header (ticket APS-Conecta/IntraVox#44, spec APS-Conecta/IntraVox#34 «Site header»
// and «Accessibility»): until the site command runs the app has no header; after it every
// sample page shows the establishment's name, its «comuna · servicio de salud» line and the
// menu, inside the app's one banner landmark, with `aria-current` on the current page and
// `aria-expanded` on «Equipos». The other looks of the menu (mobile, mega menu, public
// share) are walked once each. A page without a site header, and a public share, write no
// warning about it in Nextcloud's log (ticket APS-Conecta/IntraVox#193).

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { createLanguageShare } from './support/dav.mjs'
import { expectInicioOpen, FACTS } from './support/inicio.mjs'
import { importSeed, logLines, occ } from './support/instance.mjs'
import { openGroup, rewriteNavigation, teamLink } from './support/menu.mjs'

const APP = '/index.php/apps/intravox/'
/** What Nextcloud logs when the app gives the page a site header it refuses. */
const REFUSED_HEADER = 'Invalid siteHeader data'

/** The site's menu inside $root (a page, or the app's element). */
const mainMenu = (root) => root.getByRole('navigation', { name: 'Menú principal' })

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

// Nextcloud keeps app config cached for a few seconds after occ writes it: reload until the
// page shows what occ left.
const reloadUntilBanners = (page, count) => expect(async () => {
	await page.reload()
	await expect(mainMenu(page)).toBeVisible()
	await expect(page.locator('#intravox-app').getByRole('banner')).toHaveCount(count, { timeout: 1000 })
}).toPass({ timeout: 30_000 })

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
	const menu = mainMenu(app)
	const current = menu.locator('[aria-current="page"]')
	const equipos = menu.getByRole('link', { name: 'Equipos' })

	await login(page, accounts.staff, APP)
	await reloadUntilBanners(page, 0)
	await expect(app.locator('.intravox-site-header')).toHaveCount(0)
	expect(logLines(REFUSED_HEADER)).toEqual([])

	occ(['intravox:site', FACTS])
	await reloadUntilBanners(page, 1)
	for (const [id, title, entry, kind] of PAGES) {
		await page.goto(`${APP}#${id}`)
		await expect(page.getByRole('heading', { level: 1, name: title, exact: true })).toBeVisible()
		await expect(banner).toHaveCount(1)
		await expect(banner.getByText('SUR Chanavayita', { exact: true })).toBeVisible()
		await expect(banner.getByText('Iquique · Servicio de Salud Tarapacá', { exact: true })).toBeVisible()
		await expect(mainMenu(banner)).toBeVisible()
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

	await rewriteNavigation(page, (navigation) => ({ ...navigation, type: 'megamenu' }))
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
	const shared = mainMenu(share)
	await expect(shared.getByRole('link', { name: 'Avisos', exact: true })).toHaveAttribute('aria-current', 'page')
	await expect(share.locator('.intravox-site-header')).toHaveCount(0)
	expect(logLines(REFUSED_HEADER)).toEqual([])
	await anonymous.close()
})

test('the menu\'s submenus work from the keyboard', async ({ page, browser }) => {
	let type = 'dropdown'
	// The sample menu has no entry with both a page and children: give «Protocolos y normativa» one.
	await rewriteNavigation(page, (navigation) => ({
		...navigation,
		type,
		items: navigation.items.map((item) => item.title === 'Protocolos y normativa'
			? { ...item, children: [{ title: 'Archivo', uniqueId: 'page-ayuda' }] }
			: item),
	}))
	const menu = mainMenu(page)
	const equipos = menu.getByRole('link', { name: 'Equipos' })
	const protocolos = menu.getByRole('link', { name: 'Protocolos y normativa' })
	const home = menu.getByRole('link', { name: 'Inicio', exact: true })
	const heading = (name) => page.getByRole('heading', { level: 1, name, exact: true })
	const expanded = (trigger, state) => expect(trigger).toHaveAttribute('aria-expanded', String(state))
	const tabTo = async (target) => {
		for (let i = 0; i < 40 && !await target.evaluate((el) => el === document.activeElement); i++) {
			await page.keyboard.press('Tab')
		}
		await expect(target).toBeFocused()
	}

	occ(['intravox:site', FACTS])
	await page.clock.install()
	await login(page, accounts.staff, APP)
	await reloadUntilBanners(page, 1)

	for (type of ['dropdown', 'megamenu']) {
		await page.goto(`${APP}#page-inicio`)
		await page.reload()
		await expectInicioOpen(page)
		await expanded(equipos, false)

		await equipos.focus()
		for (const key of ['Space', 'ArrowDown']) {
			await page.keyboard.press(key)
			await expanded(equipos, true)
			await page.keyboard.press('Escape')
			await expanded(equipos, false)
		}
		await page.keyboard.press('Enter')
		await expanded(equipos, true)
		await page.keyboard.press('Enter')
		await expanded(equipos, false)
		await page.keyboard.press('Enter')
		await expanded(equipos, true)
		await expectWcag21Aa(page)

		// Opened from the keyboard, the panel closes on tabbing out even when it appears
		// under a resting pointer.
		const panel = await menu.locator('.dropdown-menu, .megamenu-dropdown').boundingBox()
		await page.keyboard.press('Escape')
		await page.mouse.move(panel.x + panel.width / 2, panel.y + 10)
		await page.keyboard.press('Space')
		await expect.poll(() => equipos.evaluate((el) => el.parentElement.matches(':hover'))).toBe(true)
		await tabTo(protocolos)
		await expanded(equipos, false)

		// A mouse press on a group's title keeps the panel and the focus inside the entry.
		await equipos.focus()
		await page.keyboard.press('Space')
		await menu.locator('.dropdown-section-header, .megamenu-column-header').filter({ hasText: 'Sectores' }).click()
		await page.clock.runFor(500)
		await expanded(equipos, true)
		await page.keyboard.press('Escape')
		await expect(equipos).toBeFocused()
		await page.mouse.move(0, 700)
		await page.keyboard.press('Space')

		// Escape from inside the panel; then tabbing out of it.
		await page.keyboard.press('Tab')
		await expect(equipos).not.toBeFocused()
		await page.keyboard.press('Escape')
		await expanded(equipos, false)
		await expect(equipos).toBeFocused()
		await page.keyboard.press('Space')
		await tabTo(protocolos)
		await expanded(equipos, false)

		// An entry with a page of its own: Space opens its panel, Enter its page.
		await page.keyboard.press('Space')
		await expanded(protocolos, true)
		await page.keyboard.press('Enter')
		await expect(heading('Protocolos y normativa')).toBeVisible()
		await expanded(protocolos, false)

		await equipos.focus()
		await page.keyboard.press('Space')
		if (type === 'dropdown') {
			const sectors = menu.getByRole('button', { name: 'Sectores', exact: true })
			await expect(sectors).toHaveAttribute('aria-expanded', 'false')
			await tabTo(sectors)
			await page.keyboard.press('Space')
			await expect(sectors).toHaveAttribute('aria-expanded', 'true')
		}
		await tabTo(menu.getByRole('link', { name: 'Sector Norte', exact: true }))
		await page.keyboard.press('Enter')
		await expect(heading('Sector Norte')).toBeVisible()
		await expanded(equipos, false)

		// The pointer keeps its rules: focus that leaves does not close what it hovers, and
		// focus that leaves one entry does not close the panel another one opened.
		await equipos.hover()
		await equipos.focus()
		await page.keyboard.press('Shift+Tab')
		await expect(equipos).not.toBeFocused()
		await expanded(equipos, true)
		await page.mouse.move(0, 700)
		await expanded(equipos, false)
		await equipos.focus()
		await protocolos.hover()
		await page.keyboard.press('Tab')
		await expect(equipos).not.toBeFocused()
		await expanded(protocolos, true)

		// A mouse click on an entry with no page closes the panel, as before.
		await equipos.hover()
		await expanded(equipos, true)
		await equipos.click()
		await page.clock.runFor(500)
		await expanded(equipos, false)
		await page.mouse.move(0, 700)
	}

	// A tap on a touch screen wide enough for this look opens it, and it stays open.
	const context = await browser.newContext({ hasTouch: true, storageState: await page.context().storageState() })
	const touch = await context.newPage()
	await touch.clock.install()
	await touch.goto(`${APP}#page-inicio`)
	const tapped = mainMenu(touch).getByRole('link', { name: 'Equipos' })
	await tapped.tap()
	await touch.clock.runFor(500)
	await expanded(tapped, true)
	await context.close()
})
