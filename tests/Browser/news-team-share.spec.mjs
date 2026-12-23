// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The news widget's team label on a public share (ticket IntraVox#61, spec IntraVox#34):
// the share endpoint builds its own items, so it must give each aviso the same label the
// logged-in widget shows (news-team.spec.mjs) — the folder directly under «Avisos» —
// and none to an item directly in «Avisos». The share covers the Spanish language folder,
// created through the OCS API as the instance's admin (the setup an editor does in Files).

import { test, expect } from '@playwright/test'
import { ensureSampleAccounts } from './support/accounts.mjs'
import { importSeed } from './support/instance.mjs'
import { createLanguageShare } from './support/dav.mjs'
import { expectAvisoTeam, expectDirectItemWithoutTeam } from './support/news.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('sample-page')
	importSeed('news-team')
})

test('the news widget on a public share shows each aviso with its team label', async ({ page, request }) => {
	const token = await createLanguageShare(request)
	await page.goto(`/index.php/apps/intravox/s/${token}#news-team-page`)

	await expectAvisoTeam(page, 'Mantención de la red de agua', 'Sector Norte')

	await expectAvisoTeam(page, 'Vacunación contra la influenza', 'Establecimiento')

	// An item directly in «Avisos» (the «Sector Norte» page itself) shows no label.
	await expectDirectItemWithoutTeam(page, 'Sector Norte')
})
