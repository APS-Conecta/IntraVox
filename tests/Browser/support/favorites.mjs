// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The app block specs' fixtures: an account's own favorite files, which the Files app's
// favorites widget serves.

import { expect } from '@playwright/test'

/**
 * The staff account's own files. Every spec that lists that account's favorites favorites
 * these names: the widget shows the oldest favorites first, whichever spec made them.
 */
export const STAFF_FILES = ['plan-staff-a.txt', 'plan-staff-b.txt', 'plan-staff-c.txt', 'plan-staff-d.txt']

/** The app block whose title reads $title. */
export const blockTitled = (page, title) => page.locator('.app-block-widget')
	.filter({ has: page.locator('.app-block-title', { hasText: title }) })

/**
 * The session's request token, waited for: the token is set once the landed page's
 * scripts ran, so a page still settling cannot send a write without it.
 */
export async function requestToken(page) {
	return (await page.waitForFunction(() => window.OC?.requestToken)).jsonValue()
}

/**
 * Uploads one file into the account's own files and favorites it, as the person: WebDAV
 * is the domain API for both steps (PUT the file, PROPPATCH its oc:favorite), reached
 * with the session the login form gave the page and the request token that session
 * carries ($requesttoken is what the browser sends on its own DAV writes). Both steps
 * answer their status, so a write the instance refused fails here, not as a missing
 * block later.
 */
export async function favorite(page, requesttoken, name) {
	const url = `/remote.php/webdav/${encodeURIComponent(name)}`
	const put = await page.request.put(url, { data: `contenido de ${name}`, headers: { requesttoken } })
	expect(put.status(), `uploading ${name}`).toBeLessThan(300)
	const propatch = await page.request.fetch(url, {
		method: 'PROPPATCH',
		headers: { 'Content-Type': 'application/xml', requesttoken },
		data: '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:set><d:prop><oc:favorite>1</oc:favorite></d:prop></d:set></d:propertyupdate>',
	})
	expect(propatch.status(), `favoriting ${name}`).toBeLessThan(300)
}
