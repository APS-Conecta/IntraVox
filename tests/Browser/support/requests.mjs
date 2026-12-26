// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The order in which the app's requests end, set by a spec: one request held, every
// request for an address left unanswered, and a wait for the app to act on the answers.

import { expect } from '@playwright/test'

/**
 * Holds the first request for $url (of $method, when given) until it is released, aborted or
 * failed (the server acts on it, but the app gets an error); the others pass.
 */
export async function hold(page, url, method) {
	let held
	await page.route(url, (route) => {
		if (held || (method && route.request().method() !== method)) return route.continue()
		held = route
	})
	return {
		requested: () => expect.poll(() => Boolean(held)).toBe(true),
		release: () => held.continue(),
		abort: () => held.abort(),
		fail: async () => {
			await held.fetch()
			await held.fulfill({ status: 500 })
		},
	}
}

/** Leaves every request for $url unanswered, so the app keeps waiting. */
export const unanswered = (page, url) => page.route(url, () => {})

/** Starts counting the app's requests in flight; the returned wait ends when only $left are. */
export function watchApi(page) {
	let pending = 0
	const api = (request) => request.url().includes('/apps/intravox/api/')
	page.on('request', (request) => { if (api(request)) pending++ })
	for (const event of ['requestfinished', 'requestfailed']) {
		page.on(event, (request) => { if (api(request)) pending-- })
	}
	// Two frames let the app act on an answer before the count of requests in flight is read.
	const frames = () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
	// The count is read on both sides of them: an answer that arrives during them is not yet acted on.
	return (left = 0) => expect.poll(async () => {
		const before = pending
		await frames()
		return before === left ? pending : before
	}).toBe(left)
}
