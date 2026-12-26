#!/usr/bin/env bash
# DIAGNOSIS ONLY (#219): once a second, what the server is busy with.
C="docker compose -f scripts/browser/compose.yaml"
while :; do
	echo "== $(date -u +%H:%M:%S.%3N) load $(cut -d' ' -f1-3 /proc/loadavg)"
	timeout 5 $C exec -T db psql -U nextcloud -d nextcloud -Atc "select pid, state, wait_event_type, wait_event, round(extract(epoch from now()-xact_start)::numeric,2), pg_blocking_pids(pid), left(regexp_replace(query, '\s+', ' ', 'g'),160) from pg_stat_activity where datname='nextcloud' and state<>'idle' and pid<>pg_backend_pid()" | sed 's/^/db /'
	timeout 5 $C exec -T redis sh -c 'redis-cli --scan --pattern "*LOCK*" | while read -r k; do echo "lock ${k%%????????????????????????} ttl $(redis-cli ttl "$k")"; done'
	timeout 5 curl -s http://127.0.0.1:8097/diag-status | sed 's/<[^>]*>/ /g' | grep -E '(GET|POST|PUT|PROPFIND|REPORT|PROPPATCH) ' | grep -vE 'diag-status| _ +[0-9.]+ ' | tr -s ' ' | sed 's/^/ap /' | cut -c1-200
	sleep 1
done
