// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The seam's first spec (ticket IntraVox#36): the sample page the seed imports opens for a
// sample account, and the axe gate finds nothing at WCAG 2.1 AA. Every later ticket of
// spec IntraVox#34 adds its own spec.mjs beside this one, with its own seed under
// support/seeds/, over the same fixtures.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'
import { expectWcag21Aa } from './support/axe.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
})

/** The sample page as the app serves it, by its uniqueId (appinfo/routes.php, page#showByUniqueId). */
const SAMPLE_PAGE = '/index.php/apps/intravox/p/page-sample'

test('the sample page opens for the staff member and passes axe at WCAG 2.1 AA', async ({ page }) => {
	await login(page, accounts.staff, SAMPLE_PAGE)
	// Exact, so the layout's content header — «IntraVox: <pageTitle>»
	// (h1#page-heading-level-1) — does not match by substring (as page-link.spec.mjs).
	await expect(page.getByRole('heading', { level: 1, name: 'Página de ejemplo', exact: true })).toBeVisible()
	await expect(page.getByText('Una página de ejemplo para la comprobación del navegador.')).toBeVisible()
	await expectWcag21Aa(page)
})
