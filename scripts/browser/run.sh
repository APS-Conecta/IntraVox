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
trap '"$here/instance.sh" down' EXIT

if ! "$here/instance.sh" up; then
	exit 1
fi
rc=0
mkdir -p probe; ( bash scripts/browser/probe.sh > probe/probe.log 2>&1 ) & probe=$!
( while :; do echo "$(date -u +%H:%M:%S) $(vmstat 1 2 | tail -1)"; done > probe/vmstat.log ) & vm=$!
stop=$(( $(date +%s) + ${LOOP_SECONDS:-0} ))
while :; do
	rm -f probe/netlog-*.json
	npx playwright test -c tests/Browser "$@" || { rc=$?; break; }
	[ "$(date +%s)" -lt "$stop" ] || break
done
date -u +%H:%M:%S.%3N; sleep 15; kill "$vm"
sleep 3; kill "$probe"
C="docker compose -f scripts/browser/compose.yaml"
$C exec -T nextcloud cat /var/log/apache-diag.log > probe/apache.log
$C exec -T nextcloud cat /var/www/html/data/nextcloud.log > probe/nextcloud.log 2>/dev/null
$C logs --no-color nextcloud db redis 2>&1 | grep -vE '"(GET|POST|PUT|HEAD|PROPFIND|REPORT)' > probe/containers.log
exit "$rc"
