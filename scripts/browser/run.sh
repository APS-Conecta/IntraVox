#!/usr/bin/env bash
# The browser seam's one-line check (spec IntraVox#34, Testing Decisions): the throwaway
# instance up, the Playwright suite in tests/Browser with its axe gate, the instance down —
# a red run tears the instance down too, a failed start included. CI
# (.github/workflows/browser.yml) runs this same script; `npm run test:browser` is the local
# entry.
#
# Prerequisites (AGENTS.md, browser seam): composer install --no-dev, npm ci, npm run build,
# npx playwright install chromium.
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
npx playwright test -c tests/Browser || rc=$?
exit "$rc"
