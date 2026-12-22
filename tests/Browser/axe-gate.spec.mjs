// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The axe gate waits for Nextcloud's loading spinner to leave #content before it analyses
// (IntraVox#86): a spinner is role="img" with no alt text, so axe reports role-img-alt on it.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
})

test('the axe gate waits for a loading icon to go away instead of reporting it', async ({ page }) => {
	await login(page, accounts.staff, '/index.php/apps/intravox')
	await expect(page.locator('#content')).toBeVisible()

	// A spinner as Nextcloud renders it, gone a second after the page opened.
	await page.evaluate(() => {
		const icon = document.createElement('span')
		icon.className = 'loading-icon'
		icon.setAttribute('role', 'img')
		document.querySelector('#content').appendChild(icon)
		setTimeout(() => icon.remove(), 1000)
	})
	await expect(page.locator('#content .loading-icon')).toHaveCount(1)

	await expectWcag21Aa(page)
})
