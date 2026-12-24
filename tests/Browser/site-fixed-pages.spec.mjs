// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The site command's fixed pages (ticket APS-Conecta/IntraVox#41, spec APS-Conecta/IntraVox#34
// «The site command»): «Protocolos y normativa», «Directorio» and «Ayuda». The groups stand for
// the ones gestion-aio declares; the roles and emails are the sample accounts' own, set here.
// The spec starts from no fixed page, since an earlier spec's run of the command writes them.

import { test, expect } from '@playwright/test'
import { ADMIN, accounts, ensureSampleAccounts, login, sessionHeaders } from './support/accounts.mjs'
import { avisoFromTemplate, PAGES_API } from './support/avisos.mjs'
import { expectWcag21Aa } from './support/axe.mjs'
import { expectTrailFromInicio, menuWithoutInicio } from './support/breadcrumb.mjs'
import { basicAuth } from './support/dav.mjs'
import { BASE, importSeed, occ, SEAM } from './support/instance.mjs'
import { menuApi } from './support/menu.mjs'

const FACTS = `${SEAM}/support/seeds/site-fixed-pages/facts.json`

const FILES = `${BASE}/remote.php/dav/files/${ADMIN.uid}/IntraVox/es`
const dav = { Authorization: basicAuth(ADMIN) }
const APP = '/index.php/apps/intravox/'
const FIXED = ['Protocolos y normativa', 'Directorio', 'Ayuda']

/** Each group, its display name and its sample members. «sector-x» stands for any other group an account is in. */
const GROUPS = [
	['cat-clinicos', 'Clínicos', [accounts.staff]],
	['cat-jefaturas', 'Jefaturas', [accounts.jefatura]],
	['service-accounts', 'Cuentas de servicio', [accounts.service]],
	['sector-x', 'Sector X', [accounts.staff, accounts.jefatura]],
]

const PROFILES = [[accounts.staff, 'Enfermera/o'], [accounts.jefatura, 'Jefe/a de SOME'], [accounts.service, 'Cuenta IA']]

test.describe.configure({ mode: 'serial' })

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	occ(['user:setting', 'admin', 'core', 'lang', 'es'])
	for (const [group, name, members] of GROUPS) {
		occ(['group:add', '--display-name', name, group])
		for (const member of members) occ(['group:adduser', group, member.uid])
	}
	for (const [account, role] of PROFILES) {
		occ(['user:profile', account.uid, 'role', role])
		occ(['user:setting', account.uid, 'settings', 'email', `${account.uid}@example.invalid`])
	}
	for (const folder of FIXED) {
		const gone = await request.delete(`${FILES}/${encodeURIComponent(folder)}`, { headers: dav })
		expect([204, 404]).toContain(gone.status())
	}
	importSeed('site-inicio')
	importSeed('site-fixed-pages')
	occ(['intravox:site', FACTS])
})

test.afterAll(async ({ browser, playwright }) => {
	const request = await playwright.request.newContext()
	for (const folder of [...FIXED, 'page-directorio-corto']) {
		await request.delete(`${FILES}/${encodeURIComponent(folder)}`, { headers: dav })
	}
	await request.dispose()
	const context = await browser.newContext()
	const page = await context.newPage()
	const menu = menuApi(page, await sessionHeaders(page, ADMIN))
	const navigation = await menu.read()
	const items = navigation.items.filter((item) => !['site-protocolos', 'site-directorio', 'site-ayuda'].includes(item.id))
	await menu.save({ ...navigation, items })
	await context.close()
	for (const [group] of GROUPS) occ(['group:delete', group])
	for (const [account] of PROFILES) occ(['user:profile', account.uid, 'role', ''])
})

/** Whether $url asks /api/people for a search from $offset. */
const isSearch = (url, offset) => {
	const { pathname, searchParams } = new URL(url)
	return pathname.endsWith('/api/people') && searchParams.has('q') && searchParams.get('offset') === String(offset)
}

/** The person's row in the people widget. */
const person = (page, account) => page.locator('.person-item', { hasText: account.displayName })

test('the menu opens each fixed page, and each one passes the axe gate', async ({ page }) => {
	await login(page, accounts.staff, `${APP}#page-inicio`)
	await expect(page.getByRole('heading', { level: 1, name: 'Inicio' })).toBeVisible()
	for (const [entry, title] of [['Protocolos y normativa', 'Protocolos y normativa'], ['Directorio', 'Directorio del personal'], ['Ayuda', 'Ayuda']]) {
		await page.getByRole('link', { name: entry, exact: true }).click()
		await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible()
		await expectWcag21Aa(page)
	}
})

test('the Directorio\'s breadcrumb starts at «Inicio»', async ({ page, browser }) => {
	const restore = await menuWithoutInicio(browser)
	try {
		await login(page, accounts.staff, `${APP}#page-directorio`)
		await expectTrailFromInicio(page, ['Inicio', 'Directorio del personal'])
	} finally {
		await restore()
	}
})

test('«Protocolos y normativa» opens with no folder and lists it once it exists', async ({ page, request }) => {
	await login(page, accounts.staff, `${APP}#page-protocolos`)
	await expect(page.locator('.fs-empty')).toBeVisible()
	await expect(page.locator('.fs-error')).toHaveCount(0)

	const folder = `${BASE}/remote.php/dav/files/${accounts.staff.uid}/${encodeURIComponent('Protocolos y normativa')}`
	const auth = { Authorization: basicAuth(accounts.staff) }
	expect((await request.fetch(folder, { method: 'MKCOL', headers: auth })).status()).toBe(201)
	try {
		expect((await request.put(`${folder}/Lavado%20de%20manos.txt`, { headers: auth, data: 'protocolo' })).status()).toBe(201)
		await page.reload()
		await expect(page.getByText('Lavado de manos')).toBeVisible()
	} finally {
		await request.delete(folder, { headers: auth })
	}
})

test('the Directorio shows the staff with their role, never the service account, and offers only the categories', async ({ page }) => {
	const answered = page.waitForResponse((response) => response.url().includes('/api/people?'))
	await login(page, accounts.staff, `${APP}#page-directorio`)
	const answer = await (await answered).json()
	expect(answer.users.map((user) => user.uid)).not.toContain(accounts.service.uid)
	expect(answer.users.map((user) => user.uid)).toContain(accounts.staff.uid)
	expect(answer.total).toBe(answer.users.length)
	expect(answer.facets[0].values.map(({ label, count }) => `${label} ${count}`).sort()).toEqual(['Clínicos 1', 'Jefaturas 1'])

	await expect(person(page, accounts.staff)).toContainText('Enfermera/o')
	await expect(person(page, accounts.staff)).toContainText(`${accounts.staff.uid}@example.invalid`)
	await expect(person(page, accounts.jefatura)).toContainText('Jefe/a de SOME')
	await expect(person(page, accounts.service)).toHaveCount(0)
	await expect(page.locator('.facet-group__value')).toHaveText(['Clínicos', 'Jefaturas'])
	await expect(page.locator('.facet-group__label')).toHaveText('Categoría')

	await page.getByRole('checkbox', { name: /Clínicos/ }).check()
	await expect(person(page, accounts.jefatura)).toHaveCount(0)
	await expect(person(page, accounts.staff)).toBeVisible()
	await expect(page.locator('.filter-chips__chip')).toContainText('Categoría: Clínicos')
	await page.getByRole('checkbox', { name: /Clínicos/ }).uncheck()

	await page.getByRole('searchbox').fill('Jefe/a de SOME')
	await expect(person(page, accounts.staff)).toHaveCount(0)
	await expect(person(page, accounts.jefatura)).toBeVisible()
})

test('the widget editor does not call the «Categoría» filter a conflict with the «not in» filter', async ({ page }) => {
	await login(page, accounts.jefatura, `${APP}#page-directorio`)
	await page.getByRole('button', { name: 'Editar esta página' }).click()
	// The widget's toolbar shows on hover.
	await page.locator('.widget-wrapper').hover()
	await page.getByRole('button', { name: 'Editar widget' }).click()
	const editor = page.locator('.vfe')
	await expect(editor.locator('.vfe__facet')).toBeVisible()
	await expect(editor.locator('.vfe__conflict')).toHaveCount(0)
})

test('«Show more» keeps what the viewer filtered', async ({ page }) => {
	await login(page, accounts.staff, `${APP}#page-directorio-corto`)
	await expect(page.locator('.person-item')).toHaveCount(1)
	await expect(page.locator('.people-count')).toBeVisible()
	const searched = page.waitForResponse((response) => isSearch(response.url(), 0))
	await page.getByRole('searchbox').fill(accounts.staff.displayName.split(' ')[1].slice(0, 1))
	const { total } = await (await searched).json()
	await expect(page.locator('.people-count')).toContainText(`1 de ${total} `)
	const answered = page.waitForResponse((response) => response.url().includes('/api/people?') && response.url().includes('offset=1'))
	await page.locator('.people-footer button').click()
	const answer = await (await answered).json()
	expect(answer.users.map((user) => user.uid)).not.toContain(accounts.service.uid)
	expect((await answered).url()).toContain('q=')
	await expect(page.locator('.person-item')).toHaveCount(2)
})

test('«Show more» during a pending refetch sends nothing', async ({ page }) => {
	await login(page, accounts.staff, `${APP}#page-directorio-corto`)
	await expect(page.locator('.people-footer button')).toBeVisible()
	const sent = []
	page.on('request', (request) => sent.push(request.url()))
	const held = []
	let holding = true
	await page.route('**/api/people?**', (route) => holding ? held.push(route) : route.continue())

	const search = page.getByRole('searchbox')
	await search.fill(accounts.staff.displayName.split(' ')[0])
	await expect.poll(() => held.length).toBe(1)
	await search.fill(accounts.jefatura.displayName.split(' ')[0])
	await expect.poll(() => held.length).toBe(2)
	await page.locator('.people-footer button').dispatchEvent('click')

	const answered = page.waitForResponse((response) => isSearch(response.url(), 0) || isSearch(response.url(), 1))
	holding = false
	// The first request is already aborted by the second, so it cannot be continued.
	await Promise.all(held.map((route) => route.continue().catch(() => {})))
	await answered
	await expect(page.locator('.person-item')).toHaveText([new RegExp(accounts.jefatura.displayName)])
	expect(sent.filter((url) => isSearch(url, 1))).toEqual([])
})

test('the way «Ayuda» gives to post and publish an aviso works', async ({ page, browser }) => {
	const headers = await sessionHeaders(page, accounts.jefatura)
	const title = `Aviso desde Ayuda ${Date.now()}`
	await page.goto(`${APP}#page-ayuda`)
	await page.getByRole('button', { name: 'Estructura de páginas' }).click()
	const tree = page.locator('.page-tree-panel')
	await tree.locator('li', { has: page.getByRole('button', { name: 'Avisos', exact: true }) }).getByRole('button', { name: 'Expandir' }).click()
	await tree.getByRole('button', { name: 'Establecimiento', exact: true }).click()
	await expect(page.getByRole('heading', { level: 1, name: 'Establecimiento' })).toBeVisible()

	const uniqueId = await avisoFromTemplate(page, title)
	const url = `${PAGES_API}/${uniqueId}`
	try {
		const created = async () => (await (await page.request.get(url, { headers })).json())
		expect((await created()).status).toBe('draft')
		await page.getByRole('button', { name: 'Borrador — haz clic para publicar' }).click()
		await expect(page.getByRole('button', { name: 'Publicada — haz clic para despublicar' })).toBeVisible()
		const saved = page.waitForResponse((response) => response.url().endsWith(`/api/pages/${uniqueId}`) && response.request().method() === 'PUT')
		await page.getByRole('button', { name: /Guardar/ }).click()
		expect((await saved).status()).toBe(200)
		expect((await created()).status).toBe('published')
		expect((await created()).path).toContain('Avisos/Establecimiento/')
	} finally {
		// The jefatura cannot delete pages.
		const context = await browser.newContext()
		const admin = await context.newPage()
		expect((await admin.request.delete(url, { headers: await sessionHeaders(admin, ADMIN) })).status()).toBe(200)
		await context.close()
	}
})

test('«Ayuda» names the unidades and links the manual, and an edit survives the next run', async ({ page, request }) => {
	await login(page, accounts.staff, `${APP}#page-ayuda`)
	await expect(page.getByText('Al instalar la intranet, la unidad era Vacunatorio Móvil.')).toBeVisible()
	await expect(page.getByRole('link', { name: 'Manual de usuario' })).toHaveAttribute('href', 'https://aps-conecta.github.io/documentation/usuario/index.html')

	const url = `${FILES}/Ayuda/Ayuda.json`
	const edited = (await (await request.get(url, { headers: dav })).text()).replace('Pregunta a quienes', 'Escribe a quienes')
	expect((await request.put(url, { headers: dav, data: edited })).ok()).toBe(true)
	occ(['intravox:site', FACTS])
	expect(await (await request.get(url, { headers: dav })).text()).toBe(edited)
})
