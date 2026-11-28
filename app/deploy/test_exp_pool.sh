#!/usr/bin/env bash
# test_exp_pool.sh — verify the EXPIRED-pool RADIUS reply.
set -u
SECRET="testing123"
[ -f /etc/freeradius/3.0/clients.conf ] && true

probe() {
  local user="$1"
  echo "--- $user ---"
  printf 'User-Name = "%s"\nUser-Password = "ExpPoolTest!2026"\nService-Type = Framed-User\nNAS-IP-Address = 127.0.0.1\n' "$user" \
    | radclient -x -r 1 -t 3 127.0.0.1:1812 auth testing123 2>&1 \
    | grep -E "Received Access-(Accept|Reject)|Framed-Pool|Mikrotik-Rate-Limit|Reply-Message|Expiration" \
    | sed 's/^/    /'
}

echo "==================== EXPIRED-POOL RADIUS TEST ===================="
probe exp_pool_test
probe exp_pool_live
echo "================================================================"
