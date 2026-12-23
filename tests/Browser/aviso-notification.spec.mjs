// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// An establishment aviso notifies all staff (ticket APS-Conecta/IntraVox#84, spec APS-Conecta/IntraVox#34): a page
// created under «Avisos/Establecimiento» gives every account that can read the storage root
// a Nextcloud notification with the aviso's title, linking to it. An aviso under a team's
// folder notifies nobody, and neither does editing an aviso. The jefatura creates and edits
// the pages through the app's API from her own session; the notifications are read as each
// account through the notifications OCS API.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { ocsHeaders } from './support/dav.mjs'
import { importSeed } from './support/instance.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	importSeed('news-team')
})

/** The parent paths an aviso is created under: the language folder, then its place in «Avisos». */
const ESTABLECIMIENTO = 'es/Avisos/Establecimiento'
const SECTOR_NORTE = 'es/Avisos/Sector Norte'
const PAGES_API = '/index.php/apps/intravox/api/pages'
const NOTIFICATIONS_API = '/ocs/v2.php/apps/notifications/api/v2/notifications?format=json'

/** A title unique to this run, so a notification found is this test's. */
const runTitle = (label) => `${label} ${Date.now()}`

/** Logs $account in, then answers the headers the app's API takes from that session: the page's request token. */
async function sessionHeaders(page, account) {
	await login(page, account, '/index.php/apps/intravox')
	return { requesttoken: await page.evaluate(() => document.head.dataset.requesttoken) }
}

/** The ids of the pages a test created, deleted afterwards so the avisos other specs list stay as their seeds hold them. */
const created = []

test.afterEach(async ({ browser }) => {
	const adminPage = await browser.newPage()
	const headers = await sessionHeaders(adminPage, ADMIN)
	for (const id of created.splice(0)) {
		const response = await adminPage.request.delete(`${PAGES_API}/${id}`, { headers })
		expect(response.status(), await response.text()).toBe(200)
	}
	await adminPage.close()
})

/** A page id unique to this run, so a later create never meets an earlier test's page file (or its lock). */
let pageCount = 0
const runPageId = () => `aviso-${Date.now()}-${pageCount++}`

/** Creates a page titled $title under $parentPath as the jefatura; answers the created page. */
async function createAviso(page, headers, title, parentPath) {
	const response = await page.request.post(PAGES_API, {
		headers,
		data: { id: runPageId(), title, parentPath, layout: { rows: [] } },
	})
	expect(response.status(), await response.text()).toBe(201)
	const aviso = await response.json()
	created.push(aviso.id)
	return aviso
}

/** The notifications $account holds, read through the OCS API once the request that causes them has answered. */
async function notificationsOf(request, account) {
	const response = await request.get(NOTIFICATIONS_API, { headers: ocsHeaders(account) })
	expect(response.status()).toBe(200)
	return (await response.json()).ocs.data
}

const titled = (notifications, title) => notifications.filter((n) => n.subject.includes(title))

test('an establishment aviso notifies the staff, linking to it, and not the service account or its author', async ({ page, request }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = runTitle('Corte de agua')

	const aviso = await createAviso(page, headers, title, ESTABLECIMIENTO)

	const [notification, ...rest] = titled(await notificationsOf(request, accounts.staff), title)
	expect(rest).toEqual([])
	expect(notification.subject).toBe(`Nuevo aviso del establecimiento: ${title}`)
	expect(notification.link).toContain(`/apps/intravox/p/${aviso.uniqueId}`)

	expect(titled(await notificationsOf(request, accounts.service), title)).toEqual([])
	expect(titled(await notificationsOf(request, accounts.jefatura), title)).toEqual([])
})

test('a team aviso notifies nobody', async ({ page, request }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = runTitle('Mantención de la bodega')

	await createAviso(page, headers, title, SECTOR_NORTE)

	expect(titled(await notificationsOf(request, accounts.staff), title)).toEqual([])
})

test('editing an establishment aviso notifies nobody', async ({ page, request }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = runTitle('Vacunación rezagados')
	const aviso = await createAviso(page, headers, title, ESTABLECIMIENTO)
	const before = titled(await notificationsOf(request, accounts.staff), title)
	expect(before).toHaveLength(1)

	const edited = `${title} corregido`
	const response = await page.request.put(`${PAGES_API}/${aviso.id}`, { headers, data: { ...aviso, title: edited } })
	expect(response.status()).toBe(200)

	const after = await notificationsOf(request, accounts.staff)
	expect(titled(after, edited)).toEqual([])
	expect(titled(after, title)).toHaveLength(1)
})
