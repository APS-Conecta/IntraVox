// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// An establishment aviso notifies all staff (tickets APS-Conecta/IntraVox#84 and APS-Conecta/IntraVox#110,
// spec APS-Conecta/IntraVox#34): a page under «Avisos/Establecimiento» gives every account that
// can read the storage root a Nextcloud notification with the aviso's title, linking to it,
// once, when readers can first open it. An aviso under a team's folder notifies nobody, and
// neither does editing a published aviso. The jefatura creates and edits
// the pages through the app's API from her own session; the notifications are read as each
// account through the notifications OCS API.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { dismissNotification, notificationsOf } from './support/dav.mjs'
import { importSeed } from './support/instance.mjs'
import { createAviso, PAGES_API } from './support/avisos.mjs'

test.beforeAll(() => {
	ensureSampleAccounts()
	// The home page: without one the app answers its first-run screen, and no page opens.
	importSeed('sample-page')
	importSeed('news-team')
})

/** The parent paths an aviso is created under: the language folder, then its place in «Avisos». */
const ESTABLECIMIENTO = 'es/Avisos/Establecimiento'
const SECTOR_NORTE = 'es/Avisos/Sector Norte'

/** A title unique to this run, so a notification found is this test's. */
const runTitle = (label) => `${label} ${Date.now()}`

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

/** createAviso(), its page recorded for the afterEach. */
async function postAviso(page, headers, title, parentPath, fields) {
	const aviso = await createAviso(page, headers, title, parentPath, fields)
	created.push(aviso.id)
	return aviso
}

const titled = (notifications, title) => notifications.filter((n) => n.subject.includes(title))

test('an establishment aviso notifies the staff, linking to it, and not the service account or its author', async ({ page, request }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = runTitle('Corte de agua')

	const aviso = await postAviso(page, headers, title, ESTABLECIMIENTO)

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

	await postAviso(page, headers, title, SECTOR_NORTE)

	expect(titled(await notificationsOf(request, accounts.staff), title)).toEqual([])
})

test('editing an establishment aviso notifies nobody', async ({ page, request }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = runTitle('Vacunación rezagados')
	const aviso = await postAviso(page, headers, title, ESTABLECIMIENTO)
	const before = titled(await notificationsOf(request, accounts.staff), title)
	expect(before).toHaveLength(1)

	const edited = `${title} corregido`
	const response = await page.request.put(`${PAGES_API}/${aviso.id}`, { headers, data: { ...aviso, title: edited } })
	expect(response.status()).toBe(200)

	const after = await notificationsOf(request, accounts.staff)
	expect(titled(after, edited)).toEqual([])
	expect(titled(after, title)).toHaveLength(1)
})

test('a draft establishment aviso notifies when it is published, once, and the link opens it', async ({ page, request, browser }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = runTitle('Cambio de horario')
	// What «Nueva página» writes from the «Aviso» template: a draft.
	const aviso = await postAviso(page, headers, title, ESTABLECIMIENTO, { status: 'draft' })
	expect(titled(await notificationsOf(request, accounts.staff), title)).toEqual([])

	await page.goto(`/index.php/apps/intravox/#${aviso.uniqueId}`)
	await page.getByRole('button', { name: 'Editar esta página' }).click()
	await page.getByRole('button', { name: 'Borrador — haz clic para publicar' }).click()
	const saved = page.waitForResponse((response) => response.url().includes('/api/pages/') && response.request().method() === 'PUT')
	await page.getByRole('button', { name: 'Guardar cambios' }).click()
	expect((await saved).status()).toBe(200)
	const [notification, ...rest] = titled(await notificationsOf(request, accounts.staff), title)
	expect(rest).toEqual([])
	expect(notification.subject).toBe(`Nuevo aviso del establecimiento: ${title}`)

	// Dismissed, then unpublished and published again: nobody is notified a second time.
	await dismissNotification(request, accounts.staff, notification)
	for (const status of ['draft', 'published']) {
		const response = await page.request.put(`${PAGES_API}/${aviso.id}`, { headers, data: { ...aviso, status } })
		expect(response.status(), await response.text()).toBe(200)
	}
	expect(titled(await notificationsOf(request, accounts.staff), title)).toEqual([])

	const context = await browser.newContext()
	const staff = await context.newPage()
	await login(staff, accounts.staff, notification.link)
	await expect(staff.getByRole('heading', { level: 1, name: title, exact: true })).toBeVisible()
	await context.close()
})
