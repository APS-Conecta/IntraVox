// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The browser seam (spec IntraVox#34, Testing Decisions; owner decision Q57): headless
// Chromium against the throwaway instance (`scripts/browser/instance.sh up`), a spec per
// feature beside this file with its own sample data, over the shared fixtures in support/
// (the instance, the sample accounts, the axe gate). One worker: one instance, one
// throwaway tree — no two specs write it at once.

import { defineConfig } from '@playwright/test'
import { BASE } from './support/instance.mjs'

export default defineConfig({
	testDir: '.',
	// Beside the specs, where a failed test's trace is collected from.
	outputDir: 'test-results',
	timeout: 5 * 60_000,
	workers: 1,
	reporter: [['list']],
	use: {
		baseURL: BASE,
		locale: 'es-CL',
		trace: 'retain-on-failure',
		// DIAGNOSIS ONLY (#219)
		serviceWorkers: process.env.SW ?? 'allow',
		launchOptions: { args: [`--log-net-log=${process.cwd()}/probe/netlog-${Date.now()}.json`] },
	},
	projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
})
