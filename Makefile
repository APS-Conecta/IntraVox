# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
# aps-common's committed copies: its PHP half in vendor/aps/common/src, its JavaScript half in src/aps.
# Everything else this repo runs is an npm or composer script.

APS ?= $(CURDIR)/../aps-common

.PHONY: aps-check aps-sync aps-drift

aps-check:
	@test -d "$(APS)/src" || { echo "aps-common not found at $(APS): clone the sibling first"; exit 1; }

aps-sync: aps-check
	rm -rf vendor/aps/common/src src/aps
	mkdir -p vendor/aps/common src/aps
	git -C "$(APS)" archive HEAD src | tar -x -C vendor/aps/common
	git -C "$(APS)" archive HEAD js | tar -x -C src/aps --strip-components=1 --exclude='*.test.js'

# `git status --porcelain`, not `git diff --exit-code`: a renamed file is one deleted and one untracked.
aps-drift: aps-sync
	@drift="$$(git status --porcelain -- vendor/aps/common/src src/aps)"; \
	if [ -n "$$drift" ]; then \
		printf '%s\n' "$$drift"; \
		echo "::error::aps-common's copies are behind the package. Run 'make aps-sync' and commit the result."; \
		exit 1; \
	fi
