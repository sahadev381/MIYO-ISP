#!/usr/bin/env bash
# test_exp_pool_full.sh — full matrix for the EXPIRED-pool routing.
set -u
PHP="sudo -n -u www-data php /var/www/html/isp-system/deploy/exp_pool_test.php"

run() {
  local user="$1"
  printf 'User-Name = "%s"\nUser-Password = "ExpPoolTest!2026"\nService-Type = Framed-User\nNAS-IP-Address = 127.0.0.1\n' "$user" \
    | radclient -x -r 1 -t 3 127.0.0.1:1812 auth testing123 2>&1 \
    | grep -E "Received Access-(Accept|Reject)|Framed-Pool|Reply-Message" \
    | sed "s/^/    /"
  echo ""
}

echo "########## 1. expired yesterday -> EXPIRED pool ##########"
run exp_pool_test

echo "########## 2. expires TODAY -> EXPIRED pool (boundary) ##########"
run exp_pool_today

echo "########## 3. expired yesterday, WITH radcheck Expiration (must still Accept) ##########"
$PHP expiration-add
run exp_pool_test
$PHP expiration-drop

echo "########## 4. not expired, WITH radcheck Expiration in the past -> Reject ##########"
$PHP expiration-past
run exp_pool_live
$PHP expiration-drop

echo "########## 5. expires tomorrow -> normal pool (no attribute) ##########"
run exp_pool_live
