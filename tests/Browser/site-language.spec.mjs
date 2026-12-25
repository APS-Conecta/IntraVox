// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The suite's accounts have no language of their own and its server forces Spanish (ticket
// APS-Conecta/IntraVox#152): such a person opens «Inicio», sees the menu with its teams and
// opens a Team page, and the RSS feed that person shares carries the same Spanish pages
// (IntraVox#154). Every other sample account has Spanish as its own language, so this is the
// spec that reads the server's.

import { test, expect } from '@playwright/test'
import { ensureAccount, languageless, sessionHeaders } from './support/accounts.mjs'
import { expectInicioOpen } from './support/inicio.mjs'
import { importSeed, occ, SEAM } from './support/instance.mjs'
import { openGroup, teamLink } from './support/menu.mjs'

const SETTINGS = ['force_language', 'default_language']

test('an account with no language of its own gets the server\'s menu, Team pages and RSS feed', async ({ page, request }) => {
	ensureAccount(languageless)
	try {
		for (const name of SETTINGS) occ(['config:system:set', name, '--value=es'])
		// The command's account has Spanish, so what is read below is what such a command writes.
		occ(['user:setting', 'admin', 'core', 'lang', 'es'])
		importSeed('site-inicio')
		occ(['intravox:site', `${SEAM}/support/seeds/site-teams/facts.json`])

		const headers = await sessionHeaders(page, languageless)
		await expectInicioOpen(page)
		await openGroup(page, 'Sectores')
		await teamLink(page, 'Sector Norte').click()
		await expect(page.getByRole('heading', { level: 1, name: 'Sector Norte' })).toBeVisible()

		// A feed reader has the feed's address and no session. The suite's pages are all Spanish, so
		// a feed in any other language has no item.
		const token = await page.request.post('/index.php/apps/intravox/api/feed/token', { headers, data: { scope: 'language' } })
		expect(token.ok()).toBe(true)
		const { feedUrl } = await token.json()
		const feed = async () => (await request.get(feedUrl)).text()
		expect(await feed()).toContain('<item>')

		// An owner with Spanish as their own language keeps it on a server that offers English.
		occ(['config:system:delete', 'force_language'])
		occ(['config:system:set', 'default_language', '--value=en'])
		occ(['user:setting', languageless.uid, 'core', 'lang', 'es'])
		expect(await feed()).toContain('<item>')
	} finally {
		// The instance is shared by every spec: its settings and accounts go back.
		for (const name of SETTINGS) occ(['config:system:delete', name])
		occ(['user:delete', languageless.uid])
	}
})
