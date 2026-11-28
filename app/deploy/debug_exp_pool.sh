#!/usr/bin/env bash
# debug_exp_pool.sh — one-shot: run radiusd in debug, fire a test request, dump the log.
set -u
LOG=/tmp/radius_debug.log

systemctl stop freeradius >/dev/null 2>&1
rm -f "$LOG"

# -X = single-threaded debug, stays in foreground
freeradius -X >"$LOG" 2>&1 &
RDPID=$!
sleep 4

printf 'User-Name = "exp_pool_test"\nUser-Password = "ExpPoolTest!2026"\nService-Type = Framed-User\nNAS-IP-Address = 127.0.0.1\n' \
  | radclient -x -r 1 -t 3 127.0.0.1:1812 auth testing123 >/tmp/radclient_out.txt 2>&1

sleep 1
kill "$RDPID" 2>/dev/null
wait "$RDPID" 2>/dev/null
systemctl start freeradius >/dev/null 2>&1

echo "==================== radclient ===================="
cat /tmp/radclient_out.txt

echo "==================== sql xlat / errors ===================="
grep -nE "sql|SQL|xlat|Unknown|ERROR|Error|error|Framed-Pool|EXPIRED|Expiration" "$LOG" | tail -60
