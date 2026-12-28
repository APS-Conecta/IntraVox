// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The photo block and the file block show a photo or a file under the day it was saved on the
// person's clock (ticket IntraVox#241). The server groups by the zone of the person's account and
// the browser writes the dates with the computer's clock, so each case sets both. Every case reads
// the same files, so an answer kept for a person in one zone would show in the next one.

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { basicAuth } from './support/dav.mjs'
import { BASE, importSeed, occ, writeSeedPage } from './support/instance.mjs'

/** The page holding every block, opened the way the app's own navigation opens a page. */
const PAGE = '/index.php/apps/intravox#story-dates-page'

/** The folder of the staff account that every block shows. */
const FOLDER = 'Fechas de muestra'

/** When each photo and file was saved. In Chile: 27 December at 20:00, and the 28th at 12:00 and at 22:00. */
const SAVED = {
	uno: '2025-12-27T23:00:00Z',
	dos: '2025-12-28T15:00:00Z',
	tres: '2025-12-29T01:00:00Z',
}

/** The dates the blocks write. */
const DATE = {
	27: { heading: 'sábado, 27 de diciembre de 2025', label: '27 de diciembre de 2025' },
	28: { heading: 'domingo, 28 de diciembre de 2025', label: '28 de diciembre de 2025' },
	29: { heading: 'lunes, 29 de diciembre de 2025', label: '29 de diciembre de 2025' },
}

/** The day and the hour each file was saved, on each clock. */
const CLOCKS = [
	{ name: 'in Chile', timezoneId: 'America/Santiago', saved: { uno: [27, '20:00'], dos: [28, '12:00'], tres: [28, '22:00'] } },
	{ name: 'east of UTC', timezoneId: 'Pacific/Auckland', saved: { uno: [28, '12:00'], dos: [29, '04:00'], tres: [29, '14:00'] } },
]

/** One pixel. */
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64')

const setZone = (zone) => occ(['user:setting', accounts.staff.uid, 'core', 'timezone', zone])

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	importSeed('sample-page') // A language serves nothing until it has a homepage (FolderContext::hasRealContent).
	const Authorization = basicAuth(accounts.staff)
	const folder = `${BASE}/remote.php/dav/files/${accounts.staff.uid}/${encodeURIComponent(FOLDER)}`
	await request.fetch(folder, { method: 'MKCOL', headers: { Authorization } }) // Answers 405 when a re-run finds the folder.
	for (const [name, saved] of Object.entries(SAVED)) {
		for (const [file, data] of [[`${name}.png`, PNG], [`${name}.txt`, name]]) {
			const put = await request.put(`${folder}/${file}`, { headers: { Authorization, 'X-OC-Mtime': String(Date.parse(saved) / 1000) }, data })
			expect(put.headers()['x-oc-mtime'], file).toBe('accepted')
		}
	}
	const block = (type, order, config) => ({ id: `story-${order}`, type, column: 1, order, config: { folderPath: `/${FOLDER}`, ...config } })
	writeSeedPage('story-dates', {
		uniqueId: 'story-dates-page',
		title: 'Fechas de muestra',
		layout: {
			rows: [{
				id: 'row-1',
				columns: 1,
				widgets: [
					block('photo-story', 1, { style: 'magazine' }),
					block('photo-story', 2, { style: 'apple' }),
					block('photo-story', 3, { style: 'travelogue', sortBy: 'taken_at' }),
					block('file-story', 4, { mode: 'timeline', granularity: 'day' }),
					block('file-story', 5, { mode: 'tiles' }),
					block('file-story', 6, { mode: 'list' }),
				],
			}],
		},
	})
	importSeed('story-dates')
})

test.afterAll(() => occ(['user:setting', '--delete', accounts.staff.uid, 'core', 'timezone']))

for (const { name, timezoneId, saved } of CLOCKS) {
	test.describe(name, () => {
		test.use({ timezoneId })

		test('a photo and a file show the day they were saved', async ({ page }) => {
			setZone(timezoneId)
			await login(page, accounts.staff, PAGE)

			const newestFirst = Object.keys(SAVED).reverse()
			/** The names under each day, newest day first, each day with its $text and each name with $extension. */
			const days = (text, extension) => [...new Set(newestFirst.map((file) => saved[file][0]))]
				.map((day) => [DATE[day][text], ...newestFirst.filter((file) => saved[file][0] === day).map((file) => file + extension)])

			for (const style of ['magazine', 'apple', 'travelogue']) {
				await expect.soft.poll(() => page.locator(`.ps-timeline--${style} section`).evaluateAll((sections) => sections.map((section) => [
					section.querySelector('h2, h3').textContent.trim(),
					...[...section.querySelectorAll('figure')].map((photo) => photo.getAttribute('aria-label').replace('Abrir la foto ', '')),
				])), style).toEqual(days('heading', '.png'))
			}

			await expect.soft.poll(() => page.locator('.fs-day').evaluateAll((sections) => sections.map((section) => [
				section.querySelector('.fs-day-date').textContent.trim(),
				...[...section.querySelectorAll('.fs-row-name')].map((file) => file.textContent.trim()),
			])), 'the days of the file block').toEqual(days('label', '.txt'))

			const pairs = (rows, file, date) => page.locator(rows).evaluateAll((found, parts) => found.map((row) => parts.map((part) => row.querySelector(part).textContent.trim())), [file, date])
			await expect.soft.poll(() => pairs('.fs-tile', '.fs-tile-name', '.fs-tile-meta'), 'the tiles')
				.toEqual(newestFirst.map((file) => [`${file}.txt`, DATE[saved[file][0]].heading]))
			await expect.soft.poll(() => pairs('.fs-list-mode .fs-row', '.fs-row-name', '.fs-row-meta'), 'the list')
				.toEqual(newestFirst.map((file) => [`${file}.txt`, `${saved[file][0]} dic 2025, ${saved[file][1]}`]))
		})
	})
}

test('an answer the browser kept in one zone is not good in another', async ({ request }) => {
	const ask = (path, headers = {}) => request.get(`${BASE}/index.php/apps/intravox/api/${path}&folder=${encodeURIComponent(`/${FOLDER}`)}&mode=timeline`, { headers: { Authorization: basicAuth(accounts.staff), ...headers } })
	for (const path of ['photo-story/photos?sortBy=mtime', 'file-story/files?granularity=day']) {
		setZone('America/Santiago')
		const kept = await ask(path)
		const revalidate = { 'If-None-Match': kept.headers().etag }
		expect((await ask(path, revalidate)).status(), `${path} in the same zone`).toBe(304)

		setZone('Pacific/Auckland')
		const answer = await ask(path, revalidate)
		expect(answer.status(), `${path} in another zone`).toBe(200)
		expect((await answer.json()).timeline.map(({ date }) => date)).toEqual(['2025-12-29', '2025-12-28'])
	}
})
