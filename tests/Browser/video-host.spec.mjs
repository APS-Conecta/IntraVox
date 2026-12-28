// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A video's platform follows its whole host name (ticket IntraVox#167): an allowed server whose
// name only contains a platform's name is not taken for that platform, on the page or in the
// widget editor. The administration page names the platforms of the servers it saves, in Spanish
// (ticket IntraVox#200). The editor opens with the video that was saved last (ticket IntraVox#222).
// The addresses are fictional and every request to them is answered here.

import { test, expect } from '@playwright/test'
import { isOnHost } from '../../src/utils/urlHost.js'
import { accounts, ADMIN, ensureSampleAccounts, login } from './support/accounts.mjs'
import { leaveEditMode, savePage } from './support/edit-mode.mjs'
import { BASE, importSeed, occ, writeSeedPage } from './support/instance.mjs'

const PAGE = '/index.php/apps/intravox/p/page-video-host'
const PEERTUBE = 'https://youtube.com.example.org/videos/embed/muestra'

/** A page of one saved video, which the tests of a saved address change. */
const SAVED = { page: '/index.php/apps/intravox/p/page-video-saved', title: 'Video guardado' }

/** The page's videos, each with autoplay and loop on: its address, its platform's name in the editor, and the options its player gets. */
const VIDEOS = [
	[PEERTUBE, 'PeerTube', { p2p: '0', peertubeLink: '0', autoplay: '1', muted: '1', loop: '1' }],
	['https://www.youtube-nocookie.com/embed/muestra0001', 'YouTube', { autoplay: '1', mute: '1', loop: '1', playlist: 'muestra0001' }],
	['https://youtube-nocookie.com.example.org/embed/muestra', null, { autoplay: '1', loop: '1' }],
	['https://player.vimeo.com/video/123456789', 'Vimeo', { autoplay: '1', muted: '1', loop: '1' }],
	['https://player.vimeo.com.example.org/embed/muestra', null, { autoplay: '1', loop: '1' }],
	['https://www.dailymotion.com/embed/video/x8muestra', 'Dailymotion', { autoplay: '1', mute: '1' }],
	['https://dailymotion.com.example.org/embed/muestra', null, { autoplay: '1', loop: '1' }],
	['https://player.twitch.tv/?video=123', 'Twitch', { video: '123', autoplay: 'true', muted: 'true' }],
	['https://twitch.tv.example.org/embed/muestra', null, { autoplay: '1', loop: '1' }],
	['https://www.tiktok.com/embed/v2/123', 'TikTok', { autoplay: '1', loop: '1' }],
	['https://tiktok.com.example.org/embed/muestra', null, { autoplay: '1', loop: '1' }],
]

test.beforeAll(() => {
	ensureSampleAccounts()
	occ(['config:app:set', 'intravox', 'video_domains', '--value', JSON.stringify(VIDEOS.map(([src]) => new URL(src).origin))])
	importSeed('sample-page')
	const widgets = VIDEOS.map(([src], i) => ({ id: `video-${i}`, type: 'video', column: 1, order: i + 1, title: src, src, autoplay: true, loop: true }))
	writeSeedPage('video-host', { uniqueId: 'page-video-host', title: 'Videos de muestra', layout: { rows: [{ id: 'row-1', columns: 1, widgets }] } })
	const saved = { id: 'video-saved', type: 'video', column: 1, order: 1, title: SAVED.title, src: PEERTUBE }
	writeSeedPage('video-host', { uniqueId: 'page-video-saved', title: 'Un video de muestra', layout: { rows: [{ id: 'row-1', columns: 1, widgets: [saved] }] } })
	importSeed('video-host')
	occ(['user:setting', ADMIN.uid, 'core', 'lang', 'es'])
	// Nextcloud's welcome wizard would cover the settings page.
	occ(['user:setting', ADMIN.uid, 'firstrunwizard', 'show', '999.0.0'])
})

test.afterAll(() => {
	occ(['config:app:delete', 'intravox', 'video_domains'])
})

test.beforeEach(async ({ page }) => {
	await page.route(/^https:\/\//, (route) => route.fulfill({ contentType: 'text/html', body: '' }))
})

test('an address is on a host by its whole name', () => {
	for (const [address, expected] of [
		['https://youtube.com/watch', true],
		['https://www.youtube.com/watch', true],
		['https://WWW.YouTube.COM/watch', true],
		['https://www.youtube.com:8443/watch', true],
		['https://www.youtube.com./watch', true],
		['https://youtube.com.example.org/watch', false],
		['https://notyoutube.com/watch', false],
		['https://youtube.community/watch', false],
		['https://example.org/youtube.com', false],
		['https://youtube.com@example.org/watch', false],
		['youtube.com', false],
		['', false],
	]) {
		expect.soft(isOnHost(address, 'vimeo.com', 'youtube.com'), `«${address}» on youtube.com`).toBe(expected)
	}
})

/** The player of the page's video at $src, whose title is its address. */
const player = (page, src) => page.locator(`iframe[title="${src}"]`)

test('a page plays a look-alike server\u2019s video as that server\u2019s, not as the platform\u2019s', async ({ page }) => {
	await login(page, accounts.staff, PAGE)

	for (const [src, , options] of VIDEOS) {
		const shown = new URL(await player(page, src).getAttribute('src'))
		expect(Object.fromEntries(shown.searchParams), src).toEqual(options)
	}
})

/** Opens the editor of the page's video at $src, in edit mode, with the keyboard: a block's buttons show on hover or focus. Answers its dialog. */
async function openVideoEditor(page, src) {
	await page.locator('.widget-wrapper').filter({ has: player(page, src) }).getByRole('button', { name: 'Editar widget' }).press('Enter')
	const dialog = page.getByRole('dialog')
	await expect(dialog.getByRole('textbox', { name: 'URL del vídeo:' })).toBeVisible()
	return dialog
}

/** Closes the editor $dialog with its button $name. */
async function closeEditor(dialog, name) {
	await dialog.getByRole('button', { name, exact: true }).click()
	await expect(dialog).toHaveCount(0)
}

/** The platform the editor names, or none. */
const expectPlatform = (dialog, platform, address) => expect(dialog.locator('.detected-platform strong'), address).toHaveText(platform ? [platform] : [])

test('the video editor names a pasted address\u2019s platform by its whole host name', async ({ page }) => {
	await login(page, accounts.jefatura, PAGE)
	await page.getByRole('button', { name: 'Editar página', exact: true }).click()
	const dialog = await openVideoEditor(page, PEERTUBE)
	const address = dialog.getByRole('textbox', { name: 'URL del vídeo:' })

	for (const [pasted, platform, kept] of [
		['https://www.youtube.com/watch?v=muestra0001', 'YouTube', 'https://www.youtube-nocookie.com/embed/muestra0001'],
		['https://youtu.be/muestra0001', 'YouTube', 'https://www.youtube-nocookie.com/embed/muestra0001'],
		['https://ym.outube.com/watch?v=muestra0001', null, 'https://ym.outube.com/watch?v=muestra0001'],
		['https://vimeo.com/123456789', 'Vimeo', 'https://player.vimeo.com/video/123456789'],
		['https://vimeo.com.example.org/video/123456789', null, 'https://vimeo.com.example.org/video/123456789'],
		['https://www.dailymotion.com/video/x8muestra', 'Dailymotion', 'https://www.dailymotion.com/embed/video/x8muestra'],
		['https://dailymotion.com.example.org/video/x8muestra', null, 'https://dailymotion.com.example.org/video/x8muestra'],
		['https://dai.ly/x8muestra', 'Dailymotion', 'https://www.dailymotion.com/embed/video/x8muestra'],
		['https://dai.ly.example.org/x8muestra', null, 'https://dai.ly.example.org/x8muestra'],
		['https://www.tiktok.com/@muestra/video/123', 'TikTok', 'https://www.tiktok.com/embed/v2/123'],
		['https://tiktok.com.example.org/video/123', null, 'https://tiktok.com.example.org/video/123'],
		['https://www.twitch.tv/videos/123', 'Twitch', `https://player.twitch.tv/?video=123&parent=${new URL(BASE).hostname}`],
		['https://twitch.tv.example.org/videos/123', null, 'https://twitch.tv.example.org/videos/123'],
	]) {
		await address.fill(pasted)
		await address.blur()
		await expect(address, pasted).toHaveValue(kept)
		await expectPlatform(dialog, platform, pasted)
	}

	await closeEditor(dialog, 'Cancelar')
	await leaveEditMode(page)
})

test('the video editor keeps the address pasted from a look-alike server', async ({ page }) => {
	await login(page, accounts.jefatura, PAGE)
	await page.getByRole('button', { name: 'Editar página', exact: true }).click()
	let dialog = await openVideoEditor(page, PEERTUBE)
	await dialog.getByRole('textbox', { name: 'URL del vídeo:' }).fill('https://player.vimeo.com.example.org/w/muestra2')
	await dialog.getByRole('textbox', { name: 'URL del vídeo:' }).blur()
	await expectPlatform(dialog, 'PeerTube')
	await closeEditor(dialog, 'Guardar')

	dialog = await openVideoEditor(page, PEERTUBE)
	await expect(dialog.getByRole('textbox', { name: 'URL del vídeo:' })).toHaveValue('https://player.vimeo.com.example.org/videos/embed/muestra2?p2p=0&peertubeLink=0')
	await closeEditor(dialog, 'Cancelar')
	await leaveEditMode(page)
})

test('an address pasted before the server answers stays in the video editor', async ({ page }) => {
	let answer
	const held = new Promise((resolve) => { answer = resolve })
	await page.route('**/api/settings/video-domains', async (route) => {
		await held
		await route.continue()
	})
	await login(page, accounts.jefatura, PAGE)
	await page.getByRole('button', { name: 'Editar página', exact: true }).click()
	const dialog = await openVideoEditor(page, PEERTUBE)
	const address = dialog.getByRole('textbox', { name: 'URL del vídeo:' })
	await address.fill('https://player.vimeo.com/video/123456789')
	await address.blur()
	await expectPlatform(dialog, 'Vimeo')
	expect.soft(await dialog.getByText('Servicio de vídeo no permitido').count(), 'no warning before the list arrives').toBe(0)
	answer()
	await expect(dialog.locator('.preview-container iframe')).toHaveAttribute('src', /^https:\/\/player\.vimeo\.com\/video\/123456789/)
	await expect(address).toHaveValue('https://player.vimeo.com/video/123456789')

	await closeEditor(dialog, 'Guardar')
	await expect(player(page, PEERTUBE)).toHaveAttribute('src', /^https:\/\/player\.vimeo\.com\/video\/123456789/)
	await leaveEditMode(page)
})

/** Edits the saved video: $change gets its address field, then the block and the page are saved and the page loads again. */
async function editSavedVideo(page, change) {
	await page.getByRole('button', { name: 'Editar página', exact: true }).click()
	const dialog = await openVideoEditor(page, SAVED.title)
	await change(dialog.getByRole('textbox', { name: 'URL del vídeo:' }))
	await closeEditor(dialog, 'Guardar')
	await savePage(page)
	await page.reload()
}

/** Waits until the saved video's player shows $address, which the playback options may follow. */
const expectPlayer = (page, address) => expect.poll(() => player(page, SAVED.title).getAttribute('src')).toContain(address)

/** Makes the server answer the page $uniqueId with $change applied to its JSON text. */
const answerPage = (page, uniqueId, change) => page.route(`**/api/pages/${uniqueId}`, async (route) => {
	if (route.request().method() !== 'GET') return route.fallback()
	const response = await route.fetch()
	await route.fulfill({ response, body: change(await response.text()) })
})

for (const [typed, shown] of [
	['https://vimeo.com/123456789', 'https://player.vimeo.com/video/123456789'],
	['https://www.twitch.tv/videos/123', `https://player.twitch.tv/?video=123&parent=${new URL(BASE).hostname}`],
]) {
	test(`a video whose server is not allowed shows ${typed} as the person typed it`, async ({ page }) => {
		await login(page, accounts.jefatura, SAVED.page)
		await editSavedVideo(page, async (address) => {
			await address.fill(typed)
			await address.blur()
			await expect(address).toHaveValue(shown)
		})
		await expectPlayer(page, shown)

		await answerPage(page, 'page-video-saved', (body) => body.replaceAll('"blocked":false', '"blocked":true'))
		await page.reload()
		await expect(page.locator('.video-blocked .url-value')).toHaveText(typed)
	})
}

test('the video editor opens with the player\u2019s address pasted over a saved video', async ({ page }) => {
	await login(page, accounts.jefatura, SAVED.page)
	await editSavedVideo(page, (address) => address.fill('https://vimeo.com/123456789'))

	for (const pasted of ['https://www.dailymotion.com/embed/video/x8muestra', 'https://www.tiktok.com/embed/v2/123', 'https://player.twitch.tv/?video=123']) {
		await editSavedVideo(page, (address) => address.fill(pasted))
		await expectPlayer(page, pasted)
		await editSavedVideo(page, (address) => expect(address).toHaveValue(pasted))
		await expectPlayer(page, pasted)
	}
})

test('the video editor names the platform of a video saved without the address a person typed', async ({ page }) => {
	await answerPage(page, 'page-video-host', (body) => body.replaceAll(/"originalSrc":"[^"]*",?/g, ''))
	await login(page, accounts.jefatura, PAGE)
	await page.getByRole('button', { name: 'Editar página', exact: true }).click()

	for (const [src, platform] of VIDEOS) {
		const dialog = await openVideoEditor(page, src)
		await expectPlatform(dialog, platform, src)
		await closeEditor(dialog, 'Cancelar')
	}
	await leaveEditMode(page)
})

test('the notices about saved video servers are in Spanish', async ({ page }) => {
	await login(page, ADMIN, '/index.php/settings/admin/intravox')
	await page.getByRole('button', { name: 'Servicios de vídeo', exact: true }).click()
	await page.getByRole('button', { name: 'Guardar la configuración de vídeo', exact: true }).click()

	const notices = page.locator('.domain-warnings li')
	await expect(notices.filter({ hasText: 'player.vimeo.com:' }))
		.toHaveText('player.vimeo.com: plataforma comercial. Considera alternativas que respetan la privacidad, como PeerTube.')
	await expect(notices.filter({ hasText: 'www.dailymotion.com:' }))
		.toHaveText('www.dailymotion.com: esta plataforma tiene problemas importantes de rastreo y privacidad. Considera usar PeerTube.')
})
