// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The axe gate (spec IntraVox#34: every page meets WCAG 2.1 AA, and an automatic check in CI
// proves it — owner decision Q54): axe over the region Nextcloud renders the app in, at
// WCAG 2.1 A and AA, zero violations. A failure lists each violation's rule, its help text
// and the selectors it hit — never the page's own text (docs/user/accessibility.md holds
// the compliance statement this gate keeps honest).

import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'

/** The WCAG 2.1 A + AA rule tags the gate runs. */
const WCAG21_AA = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']

/** The region Nextcloud renders an app's pages in. */
const CONTENT = '#content'

/** Nextcloud's loading spinner: a role="img" without alt text, so axe reports it while it is still in the DOM. */
const LOADING_ICON = `${CONTENT} .loading-icon`

/** Runs the gate on $page over $region (#content, or a dialog Nextcloud renders outside it), leaving out the $exclude selector when one is given: it fails naming #content when the page did not open, waits for the loading icons to go, and lists every violation when axe finds one. */
export async function expectWcag21Aa(page, region = CONTENT, exclude = null) {
	await expect(page.locator(CONTENT), 'the page did not open: no #content').toBeVisible()
	await expect(page.locator(LOADING_ICON), `a loading icon (${LOADING_ICON}) never went away`).toHaveCount(0)
	const axe = new AxeBuilder({ page }).include(region).withTags(WCAG21_AA)
	if (exclude) axe.exclude(exclude)
	const { violations } = await axe.analyze()
	const lines = violations.map((v) => `${v.id} (${v.impact}): ${v.help} — ${v.nodes.map((n) => n.target.join(' ')).join('; ')}`)
	expect(lines, `axe at WCAG 2.1 AA found ${violations.length} violation(s):\n${lines.join('\n')}`).toEqual([])
}
