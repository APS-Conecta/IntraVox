// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The page link by uniqueId (ticket IntraVox#60): the /p/{uniqueId} route passes the
// page's data to the template the app mounts from, so the named page opens — not the
// homepage. Every link that uses this route (the Activity provider, the aviso
// notification) lands on the page it names. The seed's page is a page other than the
// homepage (the baseline seed's «home» folder is the homepage), so a fall back to the
// homepage is a red, not a pass. A link to a page that does not exist says so (the
// toast) and lands on the homepage.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
	importSeed('page-link')
})

/** The seeded page (a page that is not the homepage), by its uniqueId (appinfo/routes.php, page#showByUniqueId). */
const LINKED_PAGE = '/index.php/apps/intravox/p/page-link'

/** A /p/{uniqueId} link whose page does not exist: the app says so (the toast) and lands on the homepage. */
const DEAD_PAGE = '/index.php/apps/intravox/p/page-that-is-not'

test('the /p/{uniqueId} link opens the named page, with its title in the tab', async ({ page }) => {
	await login(page, accounts.staff, LINKED_PAGE)

	// The named page, not the homepage the link fell back to: the page's title is
	// the h1 the app renders from the page it selected (exact, so the layout's
	// content header — «IntraVox: <pageTitle>» — does not match by substring).
	await expect(page.getByRole('heading', { level: 1, name: 'Página de destino del enlace', exact: true })).toBeVisible()
	await expect(page.getByText('Una página que no es la portada, abierta por su identificador único.')).toBeVisible()

	// The page's title is the tab's title (App.vue writes document.title from the
	// page it selected; the server-side pageTitle reaches the layout's <title>).
	await expect(page).toHaveTitle(/Página de destino del enlace/)

	await expectWcag21Aa(page)
})

test('a /p/{uniqueId} link to a page that does not exist says so and shows the homepage', async ({ page }) => {
	await login(page, accounts.staff, DEAD_PAGE)

	// The link named a page that does not exist: the app says so instead of
	// silently landing on the homepage (App.vue shows the toast when the
	// cross-language resolve of the uniqueId from the URL path fails).
	await expect(page.getByText('No se encontró esa página. Se muestra la página de inicio en su lugar.')).toBeVisible()

	// And it lands on the homepage, not an error screen.
	await expect(page.getByRole('heading', { level: 1, name: 'Página de ejemplo', exact: true })).toBeVisible()
})
