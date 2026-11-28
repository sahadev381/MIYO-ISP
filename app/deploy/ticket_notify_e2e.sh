#!/bin/bash
# ticket_notify_e2e.sh — create a ticket through the user page and verify the notification
set -u
BASE="http://127.0.0.1/isp-system"
USER="smokecheck"
PASS="SmokeCheck!2026"
TARGET="tickettest01"
JAR=$(mktemp)
cd /var/www/html/isp-system || exit 1

echo "=== 1. create test customer ==="
runuser -u www-data -- php deploy/ticket_notify_test.php setup "${1:-}"

echo
echo "=== 2. login ==="
TOKEN=$(curl -s -c "$JAR" "$BASE/index.php" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
CODE=$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' \
  -d "login=1&username=$USER&password=$PASS&csrf_token=$TOKEN" "$BASE/index.php")
echo "login http=$CODE (302 = ok)"

echo
echo "=== 3. open the ticket tab ==="
URL="$BASE/user_view.php?user=$TARGET&tab=ticket&action=add"
PAGE=$(curl -s -b "$JAR" "$URL")
ETOKEN=$(echo "$PAGE" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
echo "page bytes: $(echo "$PAGE" | wc -c) | csrf: ${ETOKEN:0:12}..."
echo "form present: $(echo "$PAGE" | grep -c 'name="create_ticket"')"

echo
echo "=== 4. POST the ticket form ==="
CODE=$(curl -s -b "$JAR" -o /tmp/tk_out.html -w '%{http_code}' \
  --data-urlencode "csrf_token=$ETOKEN" \
  --data-urlencode "create_ticket=1" \
  --data-urlencode "subject=No internet after power cut" \
  --data-urlencode "priority=High" \
  --data-urlencode "message=Router lights are on but no PPPoE session comes up." \
  "$URL")
echo "POST http=$CODE"
echo "--- alert message ---"
grep -o 'alert("\([^"\\]\|\\.\)*")' /tmp/tk_out.html | head -2
echo "--- php errors? ---"
grep -oE 'Fatal error[^<]{0,120}|Warning:[^<]{0,120}|Uncaught[^<]{0,120}' /tmp/tk_out.html | head -3

echo
echo "=== 5. database state ==="
runuser -u www-data -- php deploy/ticket_notify_test.php show

rm -f "$JAR"
