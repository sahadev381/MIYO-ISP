#!/bin/bash
# expiry_removed_test.sh — end-to-end: the edit page must NOT be able to change expiry.
#
#   1. create a throwaway customer with expiry = today+45
#   2. log in, open user_edit.php, assert there is no expiry input
#   3. POST the form (with a deliberate expiry=1999-01-01 in the body)
#   4. assert the other fields DID save and expiry is untouched
#   5. tear down
#
# Run on the server:  bash deploy/expiry_removed_test.sh
set -u
BASE="http://127.0.0.1/isp-system"
U="zzexptest01"
ADMIN="smokecheck"
ADMINPASS="SmokeCheck!2026"
JAR=$(mktemp)
DIR="$(cd "$(dirname "$0")" && pwd)"
PHP="php"
PASS=0; FAIL=0

chk() { # name expected actual
  if [ "$2" = "$3" ]; then PASS=$((PASS+1)); echo "PASS  $1  — $3";
  else FAIL=$((FAIL+1)); echo "FAIL  $1  — expected [$2] got [$3]"; fi
}

cleanup() { rm -f "$JAR"; }
trap cleanup EXIT

echo "=== setup ==="
$PHP "$DIR/expiry_removed_test.php" setup || exit 1
BEFORE=$($PHP "$DIR/expiry_removed_test.php" show)
echo "$BEFORE"
EXP_BEFORE=$(echo "$BEFORE" | awk '/^expiry/{print $2}')
BRANCH=$(echo "$BEFORE" | awk '/^branch_id/{print $2}')
chk "fixture has an expiry" "yes" "$([ "$EXP_BEFORE" != "(NULL)" ] && echo yes || echo no)"
chk "fixture has a branch" "yes" "$([ -n "$BRANCH" ] && [ "$BRANCH" != "(NULL)" ] && echo yes || echo no)"

echo
echo "=== login ==="
# The login form lives on index.php and needs its own CSRF token.
LOGINPAGE=$(curl -s -c "$JAR" -b "$JAR" "$BASE/index.php")
LTOKEN=$(echo "$LOGINPAGE" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -c "$JAR" -b "$JAR" -o /dev/null -L -X POST "$BASE/index.php" \
  --data-urlencode "login=1" \
  --data-urlencode "csrf_token=$LTOKEN" \
  --data-urlencode "username=$ADMIN" \
  --data-urlencode "password=$ADMINPASS"
if grep -qi 'PHPSESSID' "$JAR"; then echo "PASS  session cookie obtained"; PASS=$((PASS+1));
else echo "FAIL  no session cookie"; FAIL=$((FAIL+1)); fi
# Prove the session is authenticated (welcome/dashboard must not bounce to index)
WHOAMI=$(curl -s -c "$JAR" -b "$JAR" -o /dev/null -w '%{http_code}' "$BASE/users.php")
chk "authenticated session works" "200" "$WHOAMI"

echo
echo "=== GET edit page ==="
PAGE=$(curl -s -c "$JAR" -b "$JAR" "$BASE/user_edit.php?user=$U")
echo "$PAGE" > /tmp/editpage.html
chk "page has no expiry input"  "0" "$(grep -c 'name="expiry"' /tmp/editpage.html)"
chk "page has no Expiry Date label" "0" "$(grep -ci 'Expiry Date' /tmp/editpage.html)"
chk "page still has the email input" "1" "$(grep -c 'name="email"' /tmp/editpage.html)"
chk "page has no PHP error" "0" "$(grep -cEi 'Fatal error|Database error|Warning:' /tmp/editpage.html)"

TOKEN=$(grep -o 'name="csrf_token" value="[^"]*"' /tmp/editpage.html | head -1 | sed 's/.*value="//;s/"//')
chk "csrf token found" "yes" "$([ -n "$TOKEN" ] && echo yes || echo no)"
[ -z "$TOKEN" ] && { echo "aborting: no CSRF token"; exit 1; }

echo
echo "=== POST with a forged expiry ==="
curl -s -c "$JAR" -b "$JAR" -o /tmp/postres.html -w '%{http_code}' -X POST "$BASE/user_edit.php?user=$U" \
  --data-urlencode "csrf_token=$TOKEN" \
  --data-urlencode "username=$U" \
  --data-urlencode "full_name=Expiry Test RENAMED" \
  --data-urlencode "phone=9800000088" \
  --data-urlencode "address=New Address 123" \
  --data-urlencode "email=changed@example.com" \
  --data-urlencode "plan_id=" \
  --data-urlencode "branch_id=$BRANCH" \
  --data-urlencode "password=" \
  --data-urlencode "onu_serial=ONU-XYZ-1" \
  --data-urlencode "vlan=42" \
  --data-urlencode "wifi_ssid=TestSSID" \
  --data-urlencode "wifi_password=" \
  --data-urlencode "olt=1" \
  --data-urlencode "olt_port=3" \
  --data-urlencode "master_box=MB1" \
  --data-urlencode "db_box=DB1" \
  --data-urlencode "db_port=7" \
  --data-urlencode "connection_type=pppoe" \
  --data-urlencode "static_ip=" \
  --data-urlencode "router_nas_id=" \
  --data-urlencode "expiry=1999-01-01" > /tmp/postcode.txt
chk "POST did not 500" "not500" "$([ "$(cat /tmp/postcode.txt)" != "500" ] && echo not500 || echo 500)"
chk "POST page has no PHP error" "0" "$(grep -cEi 'Fatal error|Database error' /tmp/postres.html)"
SRVMSG=$(grep -o 'Error: [^<"]*' /tmp/postres.html | head -1)
echo "  server message: ${SRVMSG:-<none>}"
chk "save reported no application error" "0" "$([ -z "$SRVMSG" ] && echo 0 || echo 1)"

echo
echo "=== verify DB ==="
AFTER=$($PHP "$DIR/expiry_removed_test.php" show)
echo "$AFTER"
EXP_AFTER=$(echo "$AFTER" | awk '/^expiry/{print $2}')
chk "expiry UNCHANGED (forged 1999-01-01 ignored)" "$EXP_BEFORE" "$EXP_AFTER"
chk "full_name saved"  "Expiry Test RENAMED" "$(echo "$AFTER" | awk '/^full_name/{sub(/^full_name +/,"");print}')"
chk "phone saved"      "9800000088"           "$(echo "$AFTER" | awk '/^phone/{print $2}')"
chk "email saved"      "changed@example.com"  "$(echo "$AFTER" | awk '/^email/{print $2}')"
chk "vlan saved"       "42"                   "$(echo "$AFTER" | awk '/^vlan/{print $2}')"
chk "olt saved"        "1"                    "$(echo "$AFTER" | awk '$1=="olt"{print $2}')"
chk "olt_port saved"   "3"                    "$(echo "$AFTER" | awk '/^olt_port/{print $2}')"
chk "db_port saved"    "7"                    "$(echo "$AFTER" | awk '/^db_port/{print $2}')"

echo
echo "=== teardown ==="
$PHP "$DIR/expiry_removed_test.php" teardown

echo
echo "$PASS passed, $FAIL failed"
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
