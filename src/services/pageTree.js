// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/** The loads in flight, by their parameters. */
const loads = new Map()

/**
 * Loads the page tree; the pickers that ask for the same one while it loads share the request.
 * Nextcloud can keep a load's shared lock on every page file until the load ends, so a load per
 * picker, one after another, kept a page save out (#165).
 */
export function loadPageTree(params) {
	const key = JSON.stringify(params)
	if (!loads.has(key)) {
		loads.set(key, axios.get(generateUrl('/apps/intravox/api/pages/tree'), { params }).finally(() => loads.delete(key)))
	}
	return loads.get(key)
}
