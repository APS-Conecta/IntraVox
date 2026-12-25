// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app is called «Inicio» for Spanish staff (ticket IntraVox#74): in the top menu and in
// the browser tab's title, in the heading of a page with no title (ticket IntraVox#92), in the
// site name a shared link's preview shows (ticket IntraVox#186), and in the search results and
// the welcome screen (ticket IntraVox#188). The sample accounts' language is Spanish
// (support/accounts.mjs).

import { test, expect } from '@playwright/test'
import { accounts, ADMIN, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
})

test('the top menu entry, the tab title and the site name read «Inicio»', async ({ page }) => {
	await login(page, accounts.staff, '/index.php/apps/intravox/p/page-sample')

	// Nextcloud 34's app menu names the open app on its button.
	await expect(page.getByRole('navigation', { name: 'Aplicaciones' }).getByRole('button', { name: /actualmente en Inicio$/ })).toBeVisible()
	await expect(page.getByRole('heading', { level: 1, name: 'Página de ejemplo', exact: true })).toBeVisible()
	await expect.poll(() => page.title()).toContain('Inicio')
	expect(await page.title()).not.toContain('IntraVox')

	// The homepage is the page in home/ (the sample page): App.vue builds its title as «<page> - <app>».
	await page.goto('/index.php/apps/intravox')
	await expect.poll(() => page.title()).toBe('Página de ejemplo - Inicio')
	// The server sends no site name with the homepage: this one is the script's.
	await expect(page.locator('meta[property="og:site_name"]')).toHaveAttribute('content', 'Inicio')
})

test('a page with no title has the heading «Inicio»', async ({ page }) => {
	await page.route('**/api/pages/page-sample', async (route) => {
		const response = await route.fetch()
		await route.fulfill({ response, json: { ...await response.json(), title: '' } })
	})
	await login(page, accounts.staff, '/index.php/apps/intravox/p/page-sample')

	// The page's own text: while it loads the heading is the fallback whatever its title.
	await expect(page.getByText('Una página de ejemplo para la comprobación del navegador.')).toBeVisible()
	await expect(page.getByRole('heading', { level: 1, name: 'Inicio', exact: true })).toBeVisible()
})

test('the admin\'s app details name the app «Inicio»', async ({ page }) => {
	await login(page, ADMIN, '/index.php/settings/apps/installed/intravox')

	await expect(page.getByText('Inicio', { exact: true }).first()).toBeVisible()
})

test('the search results say «Inicio»', async ({ page }) => {
	await login(page, accounts.staff, '/index.php/apps/intravox/p/page-sample')

	await page.getByRole('search').getByRole('button').click()
	const search = page.getByRole('dialog', { name: 'Búsqueda unificada' })
	await search.getByRole('textbox').fill('Página de ejemplo')
	await expect(search.getByRole('list', { name: 'Páginas de Inicio', exact: true })
		.getByRole('link', { name: 'Página de ejemplo Página en Inicio', exact: true })).toBeVisible()
})

test('the welcome screen says «Inicio»', async ({ page }) => {
	// The service account reaches no page of the intranet, so it gets the screen of an empty site.
	await login(page, accounts.service, '/index.php/apps/intravox')

	await expect(page.getByRole('heading', { name: 'Te damos la bienvenida a Inicio', exact: true })).toBeVisible()
	await expect(page.getByText('Inicio aún no está configurado.')).toBeVisible()
})
