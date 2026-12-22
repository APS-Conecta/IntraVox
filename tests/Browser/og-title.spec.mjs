// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The Open Graph title is escaped once (ticket IntraVox#63): templates/main.php writes the
// page's title into og:title and twitter:title. A title with «&» is «&amp;»
// in the HTML; a second escape makes it «&amp;amp;». The test reads the HTML the server
// sends, because App.vue rewrites og:title in the DOM after it mounts.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('og-title')
})

test('a title with an ampersand is escaped once in the link-preview tags', async ({ page }) => {
	await login(page, accounts.staff, '/index.php/apps/intravox/p/og-title')

	// The server's HTML, not the DOM: App.vue rewrites the tags once it mounts.
	const response = await page.request.get('/index.php/apps/intravox/p/og-title')
	const html = await response.text()

	expect(html).toContain('<meta property="og:title" content="Salud &amp; Bienestar" />')
	expect(html).toContain('<meta name="twitter:title" content="Salud &amp; Bienestar" />')
	expect(html).toContain('<title>Salud &amp; Bienestar - IntraVox</title>')
})
