#!/bin/bash
# plans_edit_test.sh — the per-plan Edit modal must still save after the list
# was converted from cards to a table. Uses a throwaway plan, then deletes it.
set -u
BASE="http://127.0.0.1/isp-system"
DIR="$(cd "$(dirname "$0")" && pwd)"
JAR=$(mktemp); PASS=0; FAIL=0
chk() { if [ "$2" = "$3" ]; then PASS=$((PASS+1)); echo "PASS  $1  — $3"; else FAIL=$((FAIL+1)); echo "FAIL  $1  — expected [$2] got [$3]"; fi; }
trap 'rm -f "$JAR"' EXIT

echo "=== create throwaway plan ==="
php "$DIR/plans_edit_fixture.php" create || exit 1
ID=$(php "$DIR/plans_edit_fixture.php" id)
echo "plan id=$ID"

echo
echo "=== login ==="
LP=$(curl -s -c "$JAR" -b "$JAR" "$BASE/index.php")
LT=$(echo "$LP" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -c "$JAR" -b "$JAR" -o /dev/null -X POST "$BASE/index.php" \
  --data-urlencode "login=1" --data-urlencode "csrf_token=$LT" \
  --data-urlencode "username=smokecheck" --data-urlencode "password=SmokeCheck!2026"

PAGE=$(curl -s -c "$JAR" -b "$JAR" "$BASE/plans.php")
echo "$PAGE" > /tmp/planspage.html
chk "edit modal for the plan is present" "1" "$(grep -c "editModal$ID" /tmp/planspage.html)"
TOKEN=$(echo "$PAGE" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')

echo
echo "=== POST edit (rename + price) ==="
curl -s -c "$JAR" -b "$JAR" -o /tmp/editres.html -w '%{http_code}' -X POST "$BASE/plans.php" \
  --data-urlencode "csrf_token=$TOKEN" \
  --data-urlencode "id=$ID" \
  --data-urlencode "edit=1" \
  --data-urlencode "name=ZZ Edited Plan" \
  --data-urlencode "speed=99M/99M" \
  --data-urlencode "validity=45" \
  --data-urlencode "price_1m=1234" \
  --data-urlencode "price_3m=3500" \
  --data-urlencode "price_6m=" \
  --data-urlencode "price_12m=" \
  --data-urlencode "fup_reset=weekly" \
  --data-urlencode "fup1_limit=100" \
  --data-urlencode "fup1_speed=50M/50M" \
  --data-urlencode "fup2_limit=0" --data-urlencode "fup2_speed=" \
  --data-urlencode "fup3_limit=0" --data-urlencode "fup3_speed=" > /tmp/editcode.txt
chk "edit POST not 500" "not500" "$([ "$(cat /tmp/editcode.txt)" != "500" ] && echo not500 || echo 500)"

echo
echo "=== verify DB ==="
php "$DIR/plans_edit_fixture.php" show "$ID"

echo
echo "=== teardown ==="
php "$DIR/plans_edit_fixture.php" delete "$ID"

echo
echo "$PASS passed, $FAIL failed"
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
