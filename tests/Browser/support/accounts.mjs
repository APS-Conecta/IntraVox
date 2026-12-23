// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The seam's sample accounts (spec IntraVox#34, Testing Decisions): a jefatura (a member of
// IntraVox Editors, the group that edits every page), a staff member (IntraVox Users, read),
// a newcomer (IntraVox Users, with no file of its own marked favorite)
// and a service account (no IntraVox group, so nothing of the intranet reaches it). Every
// account datum — the account, its display name, its language, the welcome wizard — is
// written through occ; the person then logs in through the login form.

import { occ } from './instance.mjs'

/** The accounts' throwaway-instance password: it protects nothing but the instance itself. */
const PASSWORD = 'iv-sample-accounts'

/** Each sample account: its uid, its password and the display name occ wrote for it. */
export const accounts = {
	jefatura: { uid: 'sample-jefatura', password: PASSWORD, displayName: 'Josefa Arriagada' },
	staff: { uid: 'sample-staff', password: PASSWORD, displayName: 'Mateo Cárdenas' },
	newcomer: { uid: 'sample-newcomer', password: PASSWORD, displayName: 'Ignacia Painemal' },
	service: { uid: 'sample-service', password: PASSWORD, displayName: 'Cuenta de servicio' },
}

/** The instance's administrator (scripts/browser/instance.sh): the jefatura edits but cannot delete pages. */
export const ADMIN = { uid: 'admin', password: 'admin' }

// The IntraVox groups `occ intravox:setup` creates (lib/Service/SetupService.php):
// IntraVox Editors edits, IntraVox Users reads. The service account joins neither.
const GROUP_OF = {
	[accounts.jefatura.uid]: 'IntraVox Editors',
	[accounts.staff.uid]: 'IntraVox Users',
	[accounts.newcomer.uid]: 'IntraVox Users',
}

/** The idempotent half of a sample account: Spanish as its language (the suite's content language, per its ADR-0014), the welcome wizard seen, and its IntraVox group when it has one — applied on every ensure, so an account a failed run half-wrote heals. */
function writeSettings(account) {
	occ(['user:setting', account.uid, 'core', 'lang', 'es'])
	// Nextcloud's welcome wizard covers the page of an account until it has seen the
	// wizard's version: these accounts have seen them all.
	occ(['user:setting', account.uid, 'firstrunwizard', 'show', '999.0.0'])
	const group = GROUP_OF[account.uid]
	if (group) occ(['group:adduser', group, account.uid])
}

/** Ensures the sample accounts exist: each is written with its display name when missing — occ cannot change a display name later — and its settings and group are applied every time. */
export function ensureSampleAccounts() {
	for (const account of Object.values(accounts)) {
		try {
			occ(['user:info', account.uid])
		} catch {
			occ(['user:add', '--password-from-env', `--display-name=${account.displayName}`, account.uid], { OC_PASS: account.password })
		}
		writeSettings(account)
	}
}

/** Logs $account in through the login form, then lands on $path (an IntraVox page path). */
export async function login(page, account, path) {
	await page.goto('/login')
	await page.fill('input[name=user]', account.uid)
	await page.fill('input[name=password]', account.password)
	await page.click('button[type=submit]')
	await page.waitForURL(/\/apps\//)
	if (path) await page.goto(path)
}

/** Logs $account in, then answers the headers the app's API takes from that session: the page's request token. */
export async function sessionHeaders(page, account) {
	await login(page, account, '/index.php/apps/intravox')
	return { requesttoken: await page.evaluate(() => document.head.dataset.requesttoken) }
}
