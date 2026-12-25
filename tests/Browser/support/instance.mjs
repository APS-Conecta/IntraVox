// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The browser seam's instance fixture: the throwaway instance (scripts/browser) as a person
// and a spec reach it. occ runs in the instance's Nextcloud container; every write — the
// seeds, the sample accounts (accounts.mjs) — goes through it, never through the person's
// own session, and the person logs in through the login form (accounts.mjs, login()).

import { execFileSync } from 'node:child_process'
import { mkdirSync, writeFileSync } from 'node:fs'
import path, { dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))

/** compose.yaml, the one place the instance's published port is written. */
const COMPOSE_FILE = path.join(here, '../../../scripts/browser/compose.yaml')

/** The instance's address, as docker reports the port mapping compose.yaml publishes. */
export const BASE = `http://${execFileSync('docker', ['compose', '-f', COMPOSE_FILE, 'port', 'nextcloud', '80'], { encoding: 'utf8' }).trim()}`

/** The repo as the instance mounts it (scripts/browser/compose.yaml), for occ paths. */
const APP = '/var/www/html/custom_apps/intravox'

/** The seam's directory, as the instance mounts it. */
export const SEAM = `${APP}/tests/Browser`

/** Runs occ in the instance's Nextcloud container, with $env set for it; answers its output. */
export function occ(args, env = {}) {
	const flags = Object.keys(env).flatMap((name) => ['-e', name])
	return execFileSync('docker', ['compose', '-f', COMPOSE_FILE, 'exec', '-T', ...flags, '--user', 'www-data', 'nextcloud', 'php', 'occ', ...args], { encoding: 'utf8', env: { ...process.env, ...env } })
}

/** Enables the store app $app, installing it first when the instance does not have it; answers true when it had to install it. */
export function enableStoreApp(app) {
	try {
		occ(['app:enable', app])
		return false
	} catch {
		occ(['app:install', app])
		return true
	}
}

/** Imports the seed tree $name (support/seeds/$name) into the Spanish language folder, through the managed import path with skip-existing, so a re-run of the check adds what is missing and touches nothing else. */
export function importSeed(name) {
	return occ(['intravox:import', '--skip-existing', '--language', 'es', '--user', 'admin', `${SEAM}/support/seeds/${name}`])
}

/** Writes $page as the seed tree $name's page (support/seeds/$name/<uniqueId>/<uniqueId>.json), the path the importer reads, so a spec can seed a page whose content only the running instance knows. */
export function writeSeedPage(name, page) {
	const pageJson = path.join(here, 'seeds', name, page.uniqueId, `${page.uniqueId}.json`)
	mkdirSync(dirname(pageJson), { recursive: true })
	writeFileSync(pageJson, JSON.stringify(page, null, 2) + '\n')
}

/** Runs docker compose $args against the instance. */
const compose = (args) => execFileSync('docker', ['compose', '-f', COMPOSE_FILE, ...args], { encoding: 'utf8' })

/** The lines of Nextcloud's log that hold $text. */
export const logLines = (text) => compose(['exec', '-T', 'nextcloud', 'cat', '/var/www/html/data/nextcloud.log'])
	.split('\n').filter((line) => line.includes(text))

/** Installs the fixture app $name (support/apps/$name) into the instance, enabled. */
export function installFixtureApp(name) {
	compose(['cp', path.join(here, 'apps', name), 'nextcloud:/var/www/html/custom_apps/'])
	occ(['app:enable', name])
}

/** Removes the fixture app $name, so the instance is left as it was. */
export function removeFixtureApp(name) {
	occ(['app:disable', name])
	compose(['exec', '-T', 'nextcloud', 'rm', '-rf', `/var/www/html/custom_apps/${name}`])
}
