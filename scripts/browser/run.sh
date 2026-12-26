#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
# The browser seam's one-line check (spec IntraVox#34, Testing Decisions): the throwaway
# instance up, the Playwright suite in tests/Browser with its axe gate, the instance down —
# a red run tears the instance down too, a failed start included. CI
# (.github/workflows/browser.yml) runs this same script; `npm run test:browser` is the local
# entry. Arguments go to Playwright (CI passes --shard); with none the whole suite runs.
#
# Prerequisites (AGENTS.md, browser seam): Node >= 22.12, composer install --no-dev,
# npm ci, npm run build, npx playwright install chromium.
set -uo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."
here="$(dirname "${BASH_SOURCE[0]}")"

# Always down: an instance a failed start leaves behind is still a container with a
# memory ceiling on a shared host.
# A red run leaves the server's log beside the traces.
finish() {
	if [ "$?" -ne 0 ]; then
		mkdir -p tests/Browser/test-results
		docker compose -f "$here/compose.yaml" logs --no-color --timestamps nextcloud >tests/Browser/test-results/server.log 2>&1
	fi
	"$here/instance.sh" down
}
trap finish EXIT

if ! "$here/instance.sh" up; then
	exit 1
fi
rc=0
npx playwright test -c tests/Browser "$@" || rc=$?
exit "$rc"
