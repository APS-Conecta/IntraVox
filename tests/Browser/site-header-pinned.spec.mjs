// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The pinned site header and keyboard use (ticket APS-Conecta/IntraVox#45, spec
// APS-Conecta/IntraVox#34 «Site header» and «Accessibility»): the header stays at the top
// while a long page scrolls, the skip link «Saltar al contenido» is the app's first focusable
// element and lands on the page title without touching the address, no focused element ends
// under the header, header, menu and title bar targets measure 44 × 44 px, and on a low
// viewport (400 % zoom) the bar scrolls away with the page. The foot of a long page ends on
// the screen (ticket APS-Conecta/IntraVox#133), and what fits the screen does not scroll: a
// short page's footer ends at the foot of the screen (ticket APS-Conecta/IntraVox#166), with
// the page structure or «Detalles» open too (ticket APS-Conecta/IntraVox#174).

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { createLanguageShare } from './support/dav.mjs'
import { leaveEditMode } from './support/edit-mode.mjs'
import { FACTS } from './support/inicio.mjs'
import { importSeed, occ } from './support/instance.mjs'
import { openGroup, rewriteNavigation } from './support/menu.mjs'

const APP = '/index.php/apps/intravox/'
const LONG = `${APP}#page-largo`
/** The page list's address. */
const PAGES_LIST = /\/apps\/intravox\/api\/pages(\?|$)/

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	importSeed('site-inicio')
	importSeed('site-header-pinned')
	occ(['intravox:site', FACTS])
})

const title = (page) => page.getByRole('heading', { level: 1, name: 'Página larga', exact: true })
const skipLink = (page) => page.getByRole('link', { name: 'Saltar al contenido', exact: true })
const topbar = (page) => page.locator('.intravox-topbar')

const open = async (page, url = LONG) => {
	await page.goto(url)
	await expect(title(page)).toBeVisible()
	await expect(page.locator('.intravox-site-header')).toBeVisible()
}

/** Scrolls the app's scrolling layer (css/main.css) to its end. */
const scrollToEnd = async (page) => {
	const app = page.locator('#app-intravox')
	await app.evaluate((el) => el.scrollTo({ top: el.scrollHeight, behavior: 'instant' }))
	await expect.poll(() => app.evaluate((el) => el.scrollTop)).toBeGreaterThan(300)
}

/** How far the app's scrolling layer scrolls, in pixels. */
const scrollRange = (page) => page.locator('#app-intravox').evaluate((el) => el.scrollHeight - el.clientHeight)

const FOOTER = 'Posta de Salud Rural Chanavayita'

/** Gives the site a footer text, answered in place of the server's. */
const stubFooter = (page) => page.route('**/apps/intravox/api/footer**', (route) => route.fulfill({ json: { content: FOOTER } }))

/** Pixels between the site footer and the foot of the app's scrolling layer. */
const footerGap = (page) => page.locator('.intravox-footer').evaluate((el) => document.querySelector('#app-intravox').getBoundingClientRect().bottom - el.getBoundingClientRect().bottom)

/** Holds the requests to $url until the returned function is called; then $response, or the server, answers them. */
const holdRoute = async (page, url, response) => {
	let release
	const held = new Promise((resolve) => { release = resolve })
	await page.route(url, async (route) => {
		await held
		await (response ? route.fulfill(response) : route.continue())
	})
	return release
}

/** Where the focused element is: null outside the app's main content and footer. */
const focusedInContent = (page) => page.evaluate(() => {
	const el = document.activeElement
	if (!el?.closest('#intravox-app') || el.closest('.intravox-topbar, .skip-link')) return null
	const bar = document.querySelector('.intravox-topbar')
	const rect = el.getBoundingClientRect()
	const header = document.querySelector('#header').getBoundingClientRect()
	// A pinned bar covers what is above its bottom edge; a bar that scrolled away covers nothing.
	const covered = Math.max(header.bottom, bar.getBoundingClientRect().bottom)
	return { name: el.textContent.trim().slice(0, 40), top: rect.top, bottom: rect.bottom, covered, height: innerHeight }
})

/** Presses $key $times; every element of the content it focuses must be on screen and clear of the header. */
const walk = async (page, key, times) => {
	let checked = 0
	for (let i = 0; i < times; i++) {
		await page.keyboard.press(key)
		const at = await focusedInContent(page)
		if (!at) continue
		checked++
		expect(at.top, `${key}: «${at.name}» is under the header`).toBeGreaterThanOrEqual(at.covered - 1)
		// Taller than the space left: its top below the header is enough.
		if (at.bottom - at.top < at.height - at.covered) {
			expect(at.bottom, `${key}: «${at.name}» is below the screen`).toBeLessThanOrEqual(at.height + 1)
		}
	}
	return checked
}

test('the header stays at the top and tabbing stays clear of it', async ({ page }) => {
	await login(page, accounts.staff, LONG)
	await open(page)
	const header = page.locator('.intravox-site-header')
	const start = (await header.boundingBox()).y
	await scrollToEnd(page)
	expect((await header.boundingBox()).y).toBeCloseTo(start, 0)
	await expect(header).toBeInViewport()

	// The bar is on screen already: focusing in it leaves the page where it is.
	const scrolled = () => page.locator('#app-intravox').evaluate((el) => el.scrollTop)
	await page.locator('#app-intravox').evaluate((el) => el.scrollTo({ top: 600, behavior: 'instant' }))
	const read = await scrolled()
	await page.locator('.intravox-navigation .nav-link').first().focus()
	await page.keyboard.press('Tab')
	expect(await scrolled()).toBe(read)

	// Backwards from the end of the page: what comes into view comes in from under the bar.
	await page.locator('#intravox-main-content a').last().focus()
	expect(await walk(page, 'Shift+Tab', 30)).toBeGreaterThan(20)
	await page.locator('#intravox-main-content a').first().focus()
	expect(await walk(page, 'Tab', 30)).toBeGreaterThan(20)

	// A section link lands its heading just under the bar, not a second bar's height below it:
	// on the open page, and on a first load whose footer has not answered yet.
	const heading = page.getByRole('heading', { level: 2, name: 'Anexos' })
	const gap = async () => (await heading.boundingBox()).y - await topbar(page).evaluate((el) => el.getBoundingClientRect().bottom)
	/** Waits for the smooth scroll to come to rest with the heading just under the bar. */
	const landed = () => {
		let last
		return expect.poll(async () => {
			const now = await gap()
			const rest = now === last
			last = now
			return rest && now >= 0 && now < 60 ? 'just under the bar' : now
		}).toBe('just under the bar')
	}
	await open(page, `${LONG}#h-anexos`)
	await landed()

	const release = await holdRoute(page, '**/apps/intravox/api/footer**')
	await page.goto('about:blank')
	await open(page, `${LONG}#h-anexos`)
	await landed()
	release()
})

test('the skip link comes first and lands on the page title', async ({ page, browser, request }) => {
	await login(page, accounts.staff)
	// The first load, held: with no page list yet every hash is taken for a page.
	const release = await holdRoute(page, PAGES_LIST)
	await page.goto(LONG)
	await expect(skipLink(page)).toBeAttached()
	const address = page.url()
	const assertLandsOnTitle = async () => {
		const first = await page.locator('#intravox-app').evaluate((app) => [...app.querySelectorAll('a[href], button, input, [tabindex]')]
			.find((el) => !el.disabled && el.tabIndex >= 0)?.textContent.trim())
		expect(first).toBe('Saltar al contenido')
		await skipLink(page).focus()
		await expect(skipLink(page)).toBeInViewport()
		await page.keyboard.press('Enter')
		await expect(page.locator('.intravox-header h1')).toBeFocused()
		expect(page.url()).toBe(address)
	}
	await assertLandsOnTitle()
	release()
	await expect(title(page)).toBeVisible()
	await expect(page.getByRole('alert')).toHaveCount(0)
	await scrollToEnd(page)
	await assertLandsOnTitle()
	await expect(title(page)).toBeFocused()

	const anonymous = await browser.newContext()
	const share = await anonymous.newPage()
	// The share's page, held: with no title yet the link does nothing, and the address stays.
	const show = await holdRoute(share, '**/apps/intravox/api/share/*/page/*')
	await share.goto(`${APP}s/${await createLanguageShare(request)}#page-largo`)
	const early = share.url()
	await skipLink(share).focus()
	await share.keyboard.press('Enter')
	await expect(skipLink(share)).toBeFocused()
	expect(share.url()).toBe(early)
	show()
	await expect(share.locator('.public-header h1')).toHaveText('Página larga')
	const shared = share.url()
	await skipLink(share).focus()
	await share.keyboard.press('Enter')
	await expect(share.locator('.public-header h1')).toBeFocused()
	expect(share.url()).toBe(shared)
	await anonymous.close()
})

test('in edit mode the skip link lands on the title input', async ({ page }) => {
	await login(page, accounts.jefatura, LONG)
	await open(page)
	await page.getByRole('button', { name: 'Editar página', exact: true }).click()
	const input = page.locator('.page-title-input')
	await expect(input).toBeVisible()
	await skipLink(page).focus()
	await page.keyboard.press('Enter')
	await expect(input).toBeFocused()
	await expectTargets(page, '.intravox-header :is(a, button)')
	await leaveEditMode(page)
})

/** Every visible element $selector matches measures at least 44 × 44 px; it fails too when it matches none. */
async function expectTargets(page, selector) {
	await expect.poll(() => page.locator(selector).filter({ visible: true }).count(), `no visible ${selector}`).toBeGreaterThan(0)
	await expect.poll(() => page.locator(selector).evaluateAll((els) => els
		.map((el) => ({ el, rect: el.getBoundingClientRect() }))
		.filter(({ rect }) => rect.width > 0 && rect.height > 0)
		.filter(({ rect }) => rect.width < 43.9 || rect.height < 43.9)
		.map(({ el, rect }) => `${el.className} «${el.textContent.trim().slice(0, 30)}» ${Math.round(rect.width)}x${Math.round(rect.height)}`)),
	`targets under 44 × 44 px (${selector})`).toEqual([])
}

test('header, menu and title bar targets measure 44 × 44 px', async ({ page }) => {
	await login(page, accounts.jefatura, LONG)
	await open(page)
	await expectTargets(page, '.intravox-header :is(a, button)')
	await expectTargets(page, '.intravox-navigation :is(a, button)')
	await openGroup(page, 'Sectores')
	await expectTargets(page, '.dropdown-menu :is(a, button, .clickable)')

	await rewriteNavigation(page, (navigation) => ({ ...navigation, type: 'megamenu' }))
	await page.reload()
	await open(page)
	await page.locator('a.megamenu-trigger', { hasText: 'Equipos' }).hover()
	await expect(page.locator('.megamenu-dropdown')).toBeVisible()
	await expectTargets(page, '.megamenu-dropdown a')
	await expectTargets(page, '.intravox-navigation :is(a, button)')

	await page.setViewportSize({ width: 400, height: 800 })
	await expectTargets(page, '.intravox-header :is(a, button)')
	await expectTargets(page, '.intravox-navigation .mobile-nav button')
	await page.locator('.intravox-navigation .mobile-nav button').first().click()
	const popover = '.v-popper__popper--shown'
	await page.locator(`${popover} .action-button`, { hasText: 'Equipos' }).click()
	await page.locator(`${popover} .action-button`, { hasText: 'Sectores' }).click()
	await expectTargets(page, `${popover} :is(a, button, .mobile-expand-btn)`)
})

test('tabbing back through the open mega menu stays in its panel', async ({ page }) => {
	const links = Array.from({ length: 40 }, (_, i) => ({ id: `enlace-${i + 1}`, title: `Enlace ${i + 1}`, url: `https://example.org/enlace-${i + 1}` }))
	const column = { id: 'columna', title: 'Columna', url: 'https://example.org/columna', children: links }
	await login(page, accounts.staff)
	await rewriteNavigation(page, (navigation) => ({
		...navigation,
		type: 'megamenu',
		items: [{ id: 'largo', title: 'Largo', url: 'https://example.org/largo', children: [column] }],
	}))
	await open(page)
	await page.locator('a.megamenu-trigger', { hasText: 'Largo' }).hover()
	const panel = page.locator('.megamenu-dropdown')
	await expect.poll(() => panel.evaluate((el) => el.scrollHeight - el.clientHeight)).toBeGreaterThan(0)
	await panel.locator('a').last().focus()
	for (let i = 0; i < links.length; i++) {
		await page.keyboard.press('Shift+Tab')
		const at = await panel.evaluate((el) => {
			const link = document.activeElement
			const box = el.getBoundingClientRect()
			const rect = link.getBoundingClientRect()
			return { name: link.textContent.trim(), inside: el.contains(link), above: box.top - rect.top, below: rect.bottom - box.bottom }
		})
		expect(at.inside, `Shift+Tab: «${at.name}» is outside the panel`).toBe(true)
		expect(at.above, `Shift+Tab: «${at.name}» is above the panel`).toBeLessThanOrEqual(1)
		expect(at.below, `Shift+Tab: «${at.name}» is below the panel`).toBeLessThanOrEqual(1)
	}
})

test('the mobile menu without groups measures 44 × 44 px', async ({ page }) => {
	await login(page, accounts.staff)
	await rewriteNavigation(page, (navigation) => ({ ...navigation, items: navigation.items.map((item) => ({ ...item, children: [] })) }))
	await page.setViewportSize({ width: 400, height: 800 })
	await open(page)
	await page.locator('.intravox-navigation .mobile-nav button').first().click()
	await expectTargets(page, '.v-popper__popper--shown :is(a, button)')
})

test('on a low viewport the bar scrolls away and the focused element is visible', async ({ page }) => {
	await login(page, accounts.staff, LONG)
	await page.setViewportSize({ width: 320, height: 256 })
	await open(page)
	await scrollToEnd(page)
	await expect(topbar(page)).not.toBeInViewport()
	await page.locator('#intravox-main-content a').first().focus()
	expect(await walk(page, 'Tab', 30)).toBeGreaterThan(20)
	expect(await walk(page, 'Shift+Tab', 30)).toBeGreaterThan(20)
})

for (const viewport of [{ width: 1280, height: 720 }, { width: 390, height: 844 }]) {
	test(`the foot of a long page ends on the screen, ${viewport.width} px wide`, async ({ page }) => {
		await page.setViewportSize(viewport)
		await stubFooter(page)
		await login(page, accounts.staff, LONG)
		await open(page)
		const header = page.locator('.intravox-site-header')
		const start = (await header.boundingBox()).y
		const footer = page.locator('.intravox-footer')
		await expect(footer).toContainText(FOOTER)
		// Scrolled again while the page still grows (its comments load late). Nextcloud's #content
		// clips a little above the window's edge; a scroll position rounds to a whole pixel.
		await expect.poll(async () => {
			await scrollToEnd(page)
			return footer.evaluate((el) => el.getBoundingClientRect().bottom - document.querySelector('#content').getBoundingClientRect().bottom)
		}, 'pixels of the footer below the visible page').toBeLessThanOrEqual(1)
		expect((await header.boundingBox()).y).toBeCloseTo(start, 0)
		expect(await page.evaluate(() => document.scrollingElement.scrollHeight - document.scrollingElement.clientHeight)).toBe(0)
	})

	test(`the last link of a shared long page clears Nextcloud's footer, ${viewport.width} px wide`, async ({ browser, request }) => {
		const anonymous = await browser.newContext({ viewport })
		const share = await anonymous.newPage()
		await share.goto(`${APP}s/${await createLanguageShare(request)}#page-largo`)
		const last = share.locator('#intravox-main-content a').last()
		await expect(last).toBeVisible()
		// Scrolled again while the page still grows: the share loads its menu after the page.
		await expect.poll(async () => {
			await scrollToEnd(share)
			return last.evaluate((el) => el.getBoundingClientRect().bottom - document.querySelector('footer.guest-box').getBoundingClientRect().top)
		}, 'pixels of the last link below the top of Nextcloud\'s footer').toBeLessThanOrEqual(0)
		await anonymous.close()
	})
}

test('what fits the screen does not scroll', async ({ page, browser, request }) => {
	await login(page, accounts.staff)
	// The page list, held: the app shows its loading state.
	const release = await holdRoute(page, PAGES_LIST)
	await page.goto(LONG)
	await expect(page.locator('.app-content-wrapper > .loading')).toBeVisible()
	expect(await scrollRange(page)).toBe(0)
	release()

	// Signed in, with the footer below: a short page, and each screen that stands in for a page.
	await stubFooter(page)
	const notice = { hasContent: false, language: 'es', languagesWithContent: ['en'], languageNames: { es: 'Español', en: 'English' }, isAdmin: false }
	for (const [state, url, json] of [
		['.news-widget', null, null],
		['.language-fallback', '**/apps/intravox/api/languages/content-status', notice],
		['.welcome-screen', PAGES_LIST, []],
	]) {
		if (url) await page.route(url, (route) => route.fulfill({ json }))
		await page.goto('about:blank')
		await page.goto(`${APP}#page-avisos`)
		// 1300 px high: the welcome screen, the longest of the three, fits at both widths.
		for (const viewport of [{ width: 1280, height: 1300 }, { width: 390, height: 1300 }]) {
			await page.setViewportSize(viewport)
			await expect(page.locator(state)).toBeVisible()
			const footer = page.locator('.intravox-footer')
			await expect(footer).toContainText(FOOTER)
			const at = `${state}, ${viewport.width} px wide`
			expect(await scrollRange(page), at).toBe(0)
			expect(await footerGap(page), `${at}: pixels between the footer and the foot of the screen`).toBeCloseTo(0, 0)
		}
		if (url) await page.unroute(url)
	}

	const anonymous = await browser.newContext()
	const share = await anonymous.newPage()
	const address = `${APP}s/${await createLanguageShare(request)}#page-avisos`
	const fits = async (state) => {
		await expect(share.locator(state)).toBeVisible()
		expect(await scrollRange(share), state).toBe(0)
	}
	await share.goto(address)
	await fits('.public-content')

	// The share's page, held and then refused, for each state that stands in for the page.
	for (const [response, state] of [
		[{ status: 404, json: {} }, '.public-error'],
		[{ status: 401, json: { passwordRequired: true } }, '.public-password-challenge'],
	]) {
		const answer = await holdRoute(share, '**/apps/intravox/api/share/*/page/*', response)
		await share.goto('about:blank')
		await share.goto(address)
		await fits('.public-loading')
		answer()
		await fits(state)
		await share.unroute('**/apps/intravox/api/share/*/page/*')
	}
	await anonymous.close()
})

for (const width of [1280, 390]) {
	test(`with a panel open what fits the screen does not scroll, and a long panel scrolls inside itself, ${width} px wide`, async ({ page, browser, request }) => {
		const viewport = { width, height: 1000 }
		// More pages than the screen holds, answered in place of the server's.
		const tree = Array.from({ length: 60 }, (_, i) => ({ uniqueId: `page-${i + 1}`, title: `Página ${i + 1}`, children: [] }))
		const stubTree = (target, url) => target.route(url, (route) => route.fulfill({ json: { tree } }))
		/** The open tree reaches its last page, and the page behind it does not scroll. */
		const treeScrollsInside = async (target, at) => {
			const last = target.locator('.page-tree-panel').getByRole('button', { name: 'Página 60', exact: true })
			await expect(last).toBeAttached()
			expect(await scrollRange(target), `page structure, ${at}`).toBe(0)
			await last.scrollIntoViewIfNeeded()
			await expect(last).toBeInViewport({ ratio: 1 })
		}

		await page.setViewportSize(viewport)
		await stubFooter(page)
		await stubTree(page, '**/apps/intravox/api/pages/tree**')
		await login(page, accounts.jefatura, `${APP}#page-avisos`)
		await expect(page.locator('.news-widget')).toBeVisible()
		await expect(page.locator('.intravox-footer')).toContainText(FOOTER)
		const toggle = (name) => page.locator('.breadcrumb-row').getByRole('button', { name, exact: true })
		const panels = async (at) => {
			expect(await scrollRange(page), `no panel, ${at}`).toBe(0)
			await toggle('Estructura de páginas').click()
			await treeScrollsInside(page, at)
			expect(await footerGap(page), `page structure, ${at}`).toBeCloseTo(0, 0)
			await page.locator('.page-tree-panel .panel-close').click()

			await toggle('Detalles').click()
			await expect(page.locator('.app-sidebar .metadata-container')).toBeVisible()
			expect(await scrollRange(page), `«Detalles», ${at}`).toBe(0)
			expect(await footerGap(page), `«Detalles», ${at}`).toBeCloseTo(0, 0)
			await page.locator('.app-sidebar__close').click()
		}
		await panels('reading')
		await page.getByRole('button', { name: 'Editar página', exact: true }).click()
		await expect(page.locator('.page-title-input')).toBeVisible()
		// The page's edit mode is longer than the page.
		await page.setViewportSize({ width, height: 1600 })
		await panels('editing')
		await leaveEditMode(page)

		// On a lower screen «Detalles» is longer than its panel.
		await toggle('Detalles').click()
		await page.setViewportSize({ width, height: 600 })
		const sidebar = page.locator('.app-sidebar')
		await expect(sidebar.locator('.metadata-container')).toBeVisible()
		await expect.poll(() => sidebar.evaluate((el) => {
			el.scrollTo({ top: el.scrollHeight, behavior: 'instant' })
			return el.scrollTop
		})).toBeGreaterThan(0)
		expect(await sidebar.evaluate((el) => el.getBoundingClientRect().bottom)).toBeLessThanOrEqual(600)

		// A public share has the page structure under a header of its own.
		const anonymous = await browser.newContext({ viewport })
		const share = await anonymous.newPage()
		await stubTree(share, '**/apps/intravox/api/share/*/tree**')
		await share.goto(`${APP}s/${await createLanguageShare(request)}#page-avisos`)
		await share.locator('.public-breadcrumb .structure-btn').click()
		await treeScrollsInside(share, 'public share')
		await anonymous.close()
	})
}
