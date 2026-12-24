// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The suite's accounts have no language of their own and its server forces Spanish (ticket
// APS-Conecta/IntraVox#152): such a person opens «Inicio», sees the menu with its teams and
// opens a Team page. Every other sample account has Spanish as its own language, so this is the
// spec that reads the server's.

import { test, expect } from '@playwright/test'
import { ensureAccount, languageless, login } from './support/accounts.mjs'
import { importSeed, occ, SEAM } from './support/instance.mjs'
import { openGroup, teamLink } from './support/menu.mjs'

const SETTINGS = ['force_language', 'default_language']

test('an account with no language of its own gets the server\'s menu and Team pages', async ({ page }) => {
	ensureAccount(languageless)
	try {
		for (const name of SETTINGS) occ(['config:system:set', name, '--value=es'])
		// The command's account has Spanish, so what is read below is what such a command writes.
		occ(['user:setting', 'admin', 'core', 'lang', 'es'])
		importSeed('site-inicio')
		occ(['intravox:site', `${SEAM}/support/seeds/site-teams/facts.json`])

		await login(page, languageless, '/apps/intravox/')
		await expect(page.getByRole('heading', { level: 1, name: 'Inicio' })).toBeVisible()
		await openGroup(page, 'Sectores')
		await teamLink(page, 'Sector Norte').click()
		await expect(page.getByRole('heading', { level: 1, name: 'Sector Norte' })).toBeVisible()
	} finally {
		// The instance is shared by every spec: its settings and accounts go back.
		for (const name of SETTINGS) occ(['config:system:delete', name])
		occ(['user:delete', languageless.uid])
	}
})
