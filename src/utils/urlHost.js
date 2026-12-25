// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Whether an address is on one of the hosts, or on a subdomain of one. Whole
 * names are compared, so youtube.com.example.org is not on youtube.com.
 *
 * @param {string|URL} url the address; one that does not parse is on no host
 * @param {...string} hosts lower-case host names
 * @return {boolean}
 */
export function isOnHost(url, ...hosts) {
	let hostname;
	try {
		hostname = new URL(url).hostname.replace(/\.$/, '');
	} catch {
		return false;
	}
	return hosts.some((host) => hostname === host || hostname.endsWith('.' + host));
}
