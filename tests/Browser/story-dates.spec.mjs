// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The photo block and the file block show a photo or a file under the day it was saved on the
// person's clock (ticket IntraVox#241). The server groups by the zone of the person's account and
// the browser writes the dates with the computer's clock, so each case sets both. Every case reads
// the same files, so an answer kept for a person in one zone would show in the next one.
//
// A photo with a camera's date shows the day its camera wrote, wherever the photo block writes it (ticket IntraVox#248).

import { test, expect } from '@playwright/test'
import { accounts, ensureSampleAccounts, login } from './support/accounts.mjs'
import { basicAuth } from './support/dav.mjs'
import { BASE, importSeed, occ, writeSeedPage } from './support/instance.mjs'

/** The page holding every block, opened the way the app's own navigation opens a page. */
const PAGE = '/index.php/apps/intravox#story-dates-page'

/** The folder of the staff account that every block shows. */
const FOLDER = 'Fechas de muestra'

/** The same for the photos with a camera's date: the page, the folder with one folder per photo, and the folder of «on this day». */
const CAMERA_PAGE = '/index.php/apps/intravox#camera-dates-page'
const CAMERA_FOLDER = 'Fotos con fecha de muestra'
const TODAY_FOLDER = 'Un día como hoy de muestra'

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

/** The photos of the page of camera dates: the hour its camera wrote and the offset of its clock, or the hour its file was saved. */
const PHOTOS = {
	'sin-zona-0030': { hour: '00:30' },
	'sin-zona-1200': { hour: '12:00' },
	'sin-zona-2330': { hour: '23:30' },
	'chile-2330': { hour: '23:30', offset: '-03:00' },
	'sin-camara-2200': { saved: '22:00' },
}

/** The day of those photos, and for «on this day» today's day in the last leap year, which has every day a year can have. */
const DAY = '2025-12-28'
const LEAP_YEAR = Math.floor((new Date().getUTCFullYear() - 1) / 4) * 4
const TODAY = `${LEAP_YEAR}${new Date().toISOString().slice(4, 10)}`

/** A JPEG file with no picture, so with no preview: only the date its camera wrote, and the offset of its clock when it has one. */
function cameraPhoto(date, offset) {
	const texts = [[0x9003, `${date}\0`], ...(offset ? [[0x9011, `${offset}\0`]] : [])]
	const entry = (tag, type, count, value) => {
		const bytes = Buffer.alloc(12)
		bytes.writeUInt16LE(tag, 0)
		bytes.writeUInt16LE(type, 2)
		bytes.writeUInt32LE(count, 4)
		bytes.writeUInt32LE(value, 8)
		return bytes
	}
	const directory = (entries) => Buffer.concat([Buffer.from([entries.length, 0]), ...entries, Buffer.alloc(4)])
	const start = 8 + 18 // The TIFF header and the first directory, whose one entry points to the camera's.
	let at = start + 6 + 12 * texts.length
	const camera = directory(texts.map(([tag, text]) => entry(tag, 2, text.length, (at += text.length) - text.length)))
	const exif = Buffer.concat([Buffer.from('Exif\0\0II*\0\x08\0\0\0', 'latin1'), directory([entry(0x8769, 4, 1, start)]), camera, Buffer.from(texts.map(([, text]) => text).join(''))])
	return Buffer.concat([Buffer.from([0xFF, 0xD8, 0xFF, 0xE1, 0, exif.length + 2]), exif, Buffer.from([0xFF, 0xD9, 0, 2])]) // PHP reads a length after the end mark too.
}

/** Puts $files, each [path, when it was saved, its data], in the staff account's $folder. */
async function putFiles(request, folder, files) {
	const Authorization = basicAuth(accounts.staff)
	const root = `${BASE}/remote.php/dav/files/${accounts.staff.uid}`
	const url = (path) => `${root}/${path.split('/').map(encodeURIComponent).join('/')}`
	for (const made of new Set([folder, ...files.map(([path]) => `${folder}/${path}`.split('/').slice(0, -1).join('/'))])) {
		await request.fetch(url(made), { method: 'MKCOL', headers: { Authorization } }) // Answers 405 when a re-run finds the folder.
	}
	for (const [path, saved, data] of files) {
		const put = await request.put(url(`${folder}/${path}`), { headers: { Authorization, 'X-OC-Mtime': String(Date.parse(saved) / 1000) }, data })
		expect(put.headers()['x-oc-mtime'], path).toBe('accepted')
	}
}

/** The photos of the page of camera dates as files of $day. A camera's file was saved two days later. */
const photosOf = (day, path) => Object.entries(PHOTOS).map(([name, { hour, offset, saved }]) => saved
	? [path(`${name}.png`), `${day}T${saved}:00-03:00`, PNG]
	: [path(`${name}.jpg`), new Date(Date.parse(`${day}T15:00:00Z`) + 2 * 86400_000).toISOString(), cameraPhoto(`${day.replaceAll('-', ':')} ${hour}:00`, offset)])

/** The answer of $path of the app's API to the staff account. */
const ask = (request, path, headers = {}) => request.get(`${BASE}/index.php/apps/intravox/api/${path}`, { headers: { Authorization: basicAuth(accounts.staff), ...headers } })

const setZone = (zone) => occ(['user:setting', accounts.staff.uid, 'core', 'timezone', zone])

test.beforeAll(async ({ request }) => {
	ensureSampleAccounts()
	importSeed('sample-page') // A language serves nothing until it has a homepage (FolderContext::hasRealContent).
	await putFiles(request, FOLDER, Object.entries(SAVED).flatMap(([name, saved]) => [[`${name}.png`, saved, PNG], [`${name}.txt`, saved, name]]))
	await putFiles(request, CAMERA_FOLDER, photosOf(DAY, (file) => `${file.split('.')[0]}/${file}`))
	await putFiles(request, TODAY_FOLDER, photosOf(TODAY, (file) => file))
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
	const photoFolders = Object.keys(PHOTOS).map((name) => `/${CAMERA_FOLDER}/${name}`)
	writeSeedPage('camera-dates', {
		uniqueId: 'camera-dates-page',
		title: 'Fotos con fecha de muestra',
		layout: {
			rows: [{
				id: 'row-1',
				columns: 1,
				widgets: [
					...photoFolders.map((folderPath, order) => block('photo-story', order + 1, { folderPath, mode: 'highlights' })),
					block('photo-story', 11, { folderPath: `/${CAMERA_FOLDER}`, style: 'apple', sortBy: 'taken_at', sortOrder: 'asc' }),
					block('photo-story', 12, { folderPath: `/${CAMERA_FOLDER}/chile-2330`, style: 'magazine', sortBy: 'taken_at' }),
					block('photo-story', 13, { folderPath: `/${CAMERA_FOLDER}/sin-camara-2200`, style: 'travelogue', sortBy: 'taken_at' }),
					block('photo-story', 14, { folderPath: `/${TODAY_FOLDER}`, mode: 'on-this-day' }),
				],
			}],
		},
	})
	importSeed('camera-dates')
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

/** The photos in the order they were taken: 22:00 in Chile is 01:00 of the 29th in UTC, after the photos with no zone. */
const TAKEN = ['sin-zona-0030.jpg', 'sin-zona-1200.jpg', 'sin-zona-2330.jpg', 'sin-camara-2200.png', 'chile-2330.jpg']

test.describe('a photo shows the day its camera wrote', () => {
	test.use({ timezoneId: 'America/Santiago', viewport: { width: 1280, height: 8000 } }) // A photo asks for its preview only when it is in view.
	test.beforeEach(() => setZone('America/Santiago'))

	/** Opens the page of camera dates. No photo has a preview, so each tile writes its name and its date. */
	const open = async (page) => {
		await page.route('**/core/preview**', (route) => route.abort())
		await login(page, accounts.staff, CAMERA_PAGE)
	}
	/** The text of each of $parts in each element $rows matches. */
	const read = (page, rows, parts) => page.locator(rows).evaluateAll((found, inside) => found.map((row) => inside.map((part) => row.querySelector(part)?.textContent.trim())), parts)

	test('in the caption of the main highlight, under its day and on its tile', async ({ page }) => {
		await open(page)

		await expect.soft.poll(() => read(page, '.ps-hero-caption', ['strong', 'span']), 'the main highlights')
			.toEqual([...TAKEN.slice(0, 3), 'chile-2330.jpg', 'sin-camara-2200.png'].map((name) => [name, DATE[28].label]))
		await expect.soft.poll(() => read(page, '.ps-timeline--apple section', ['h3']), 'the days').toEqual([[DATE[28].heading]])
		await expect.soft.poll(() => read(page, '.ps-timeline--apple .ps-tile-placeholder-meta', ['strong', 'span']), 'the tiles')
			.toEqual(TAKEN.map((name) => [name, '28 dic 2025']))
	})

	/** The answer is moved to New Year's Day, the one day whose evening before is of another year. */
	test('in «on this day», with its year', async ({ page }) => {
		await page.route(/photo-story\/photos\?.*mode=on-this-day/, async (route) => {
			const response = await route.fetch()
			await route.fulfill({ response, body: (await response.text()).replaceAll(TODAY, `${LEAP_YEAR}-01-01`) })
		})
		await open(page)

		await expect.poll(() => read(page, '.ps-on-this-day .ps-year', ['h4']), 'the years').toEqual([[String(LEAP_YEAR)]])
		expect((await read(page, '.ps-on-this-day .ps-tile-placeholder-meta', ['strong', 'span'])).sort())
			.toEqual([...TAKEN].sort().map((name) => [name, `1 ene ${LEAP_YEAR}`]))
	})

	test('while the server has not answered with the days', async ({ page }) => {
		await page.route(/photo-story\/photos\?.*(chile-2330|sin-camara-2200).*mode=timeline/, async (route) => {
			const response = await route.fetch()
			await route.fulfill({ response, json: { ...await response.json(), timeline: [] } })
		})
		await open(page)

		for (const style of ['magazine', 'travelogue']) {
			await expect.soft.poll(() => read(page, `.ps-timeline--${style} section`, ['h2, h3']), style).toEqual([[DATE[28].heading]])
		}
	})

	test('in the open photo, with its hour', async ({ page }) => {
		await open(page)

		for (const [name, { hour, saved }] of Object.entries(PHOTOS)) {
			await page.locator('.ps-timeline--apple figure').filter({ hasText: name }).click()
			await expect.soft(page.locator('.ps-lb-pill-date'), name).toHaveText(`${DATE[28].heading} · ${hour ?? saved}`)
			await page.keyboard.press('Escape')
			await expect(page.locator('.ps-lb-pill-date')).toHaveCount(0)
		}
	})

	test('after its date is corrected in a file saved at the same moment', async ({ request }) => {
		const folder = 'Foto corregida de muestra'
		const days = `photo-story/photos?folder=${encodeURIComponent(`/${folder}`)}&mode=timeline&sortBy=taken_at`
		const put = (day) => putFiles(request, folder, [['corregida.jpg', '2025-12-30T15:00:00Z', cameraPhoto(`2025:12:${day} 12:00:00`)]])
		await put(27)
		const kept = await ask(request, days)
		expect((await kept.json()).timeline.map(({ date }) => date)).toEqual(['2025-12-27'])

		await put(28)
		const answer = await ask(request, days, { 'If-None-Match': kept.headers().etag })
		expect(answer.status()).toBe(200)
		expect((await answer.json()).timeline.map(({ date }) => date)).toEqual(['2025-12-28'])
	})
})

test('an answer the browser kept in one zone is not good in another', async ({ request }) => {
	for (const block of ['photo-story/photos?sortBy=mtime', 'file-story/files?granularity=day']) {
		const path = `${block}&folder=${encodeURIComponent(`/${FOLDER}`)}&mode=timeline`
		setZone('America/Santiago')
		const kept = await ask(request, path)
		const revalidate = { 'If-None-Match': kept.headers().etag }
		expect((await ask(request, path, revalidate)).status(), `${path} in the same zone`).toBe(304)

		setZone('Pacific/Auckland')
		const answer = await ask(request, path, revalidate)
		expect(answer.status(), `${path} in another zone`).toBe(200)
		expect((await answer.json()).timeline.map(({ date }) => date)).toEqual(['2025-12-29', '2025-12-28'])
	}
})
