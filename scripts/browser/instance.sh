#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
# The browser seam's throwaway instance (compose.yaml in this directory): up, down, clean.
#
#   scripts/browser/instance.sh up      Nextcloud 34 + PostgreSQL + Redis + Team folders + this
#                                       repo's IntraVox, `occ intravox:setup --skip-demo`
#                                       (bare: the group folder, the groups and the grants;
#                                       the sample data lands with the specs)
#   scripts/browser/instance.sh down    stop it (keep the volumes)
#   scripts/browser/instance.sh clean   wipe it, database included
#
# The one-line check is `npm run test:browser` (scripts/browser/run.sh): up, the suite, down.
# ia's instance-up (APS-Conecta/ia@498500b Makefile) is the pattern this follows.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."   # the repo root: the app the instance mounts
COMPOSE="docker compose -f scripts/browser/compose.yaml"
OCC="$COMPOSE exec --user www-data nextcloud php occ"

wait_healthy() {
	# up --wait waits for the healthchecks; the first up also runs the install.
	$COMPOSE up -d --wait
}

up() {
	wait_healthy
	# Docker creates custom_apps/ root-owned for this repo's bind mount.
	$COMPOSE exec nextcloud chown www-data:www-data /var/www/html/custom_apps
	# IntraVox's storage root is a group folder, so Team folders comes first.
	$OCC app:enable groupfolders 2>/dev/null || $OCC app:install groupfolders
	$OCC app:enable intravox
	# Bare mode: no demo data, no boilerplate home — the specs' seeds are the content.
	$OCC intravox:setup --skip-demo
	# Restart AFTER enabling: the web server's PHP processes cache the route collection and
	# the enabled apps in APCu, and occ cannot invalidate it (APS-Conecta/ia@498500b
	# Makefile, instance-up; Estadística's Makefile, farmacia d4b7e43).
	# DIAGNOSIS ONLY (#219)
	$COMPOSE exec -T nextcloud bash -s <<'IN'
a2enmod -q status
cat > /etc/apache2/conf-enabled/zz-diag.conf <<'C'
ExtendedStatus On
LogFormat "%{%H:%M:%S}t.%{msec_frac}t us=%D %X %s pid=%P k=%k %m %U" diag
<Location /diag-status>
SetHandler server-status
Require all granted
</Location>
C
sed -i 's#^\s*CustomLog .*#CustomLog /var/log/apache-diag.log diag#' /etc/apache2/sites-enabled/000-default.conf
IN
	$COMPOSE exec -T db psql -U nextcloud -d nextcloud -qc "alter system set log_min_duration_statement=300" -c "alter system set log_lock_waits=on" -c "alter system set log_checkpoints=on" -c "select pg_reload_conf()"
	$COMPOSE restart nextcloud
	wait_healthy
	echo "Instance ready at http://$($COMPOSE port nextcloud 80) (admin / admin)"
}

down() { $COMPOSE down; }
clean() { $COMPOSE down -v; }

case "${1:-}" in
	up) up ;;
	down) down ;;
	clean) clean ;;
	*) echo "usage: $0 up|down|clean" >&2; exit 2 ;;
esac
