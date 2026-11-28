#!/bin/bash
# email_edit_test.sh — end-to-end: edit a customer's email + expiry through the UI
set -u
BASE="http://127.0.0.1/isp-system"
USER="smokecheck"
PASS="SmokeCheck!2026"
TARGET="emailtest01"
NEW_EMAIL="new.address@example.com"
NEW_EXPIRY="2027-06-15"
JAR=$(mktemp)
cd /var/www/html/isp-system || exit 1

echo "=== 1. create throwaway customer ==="
runuser -u www-data -- php deploy/email_edit_test.php setup

echo
echo "=== 2. create temp admin ==="
runuser -u www-data -- php deploy/smoke_admin.php create

echo
echo "=== 3. log in ==="
TOKEN=$(curl -s -c "$JAR" "$BASE/index.php" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
CODE=$(curl -s -b "$JAR" -c "$JAR" -o /tmp/li.html -w '%{http_code}' \
  -d "login=1&username=$USER&password=$PASS&csrf_token=$TOKEN" "$BASE/index.php")
echo "login http=$CODE (302 = success)"

echo
echo "=== 4. open edit page, grab its CSRF token ==="
PAGE=$(curl -s -b "$JAR" "$BASE/user_edit.php?user=$TARGET")
ETOKEN=$(echo "$PAGE" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
echo "edit csrf: ${ETOKEN:0:12}..."
echo "email field present in HTML: $(echo "$PAGE" | grep -c 'name="email"')"
echo "expiry field present in HTML: $(echo "$PAGE" | grep -c 'name="expiry"')"
echo "current email value in HTML: $(echo "$PAGE" | tr -d '\n' | grep -o 'name="email"[^>]*value="[^"]*"' | grep -o 'value="[^"]*"')"
echo "current expiry value in HTML: $(echo "$PAGE" | tr -d '\n' | grep -o 'name="expiry"[^>]*value="[^"]*"' | grep -o 'value="[^"]*"')"

echo
echo "=== 5. POST the edit form (new email + new expiry) ==="
CODE=$(curl -s -b "$JAR" -o /tmp/edit_out.html -w '%{http_code}' \
  --data-urlencode "csrf_token=$ETOKEN" \
  --data-urlencode "save_user=1" \
  --data-urlencode "username=$TARGET" \
  --data-urlencode "full_name=Email Test User" \
  --data-urlencode "phone=9800000001" \
  --data-urlencode "email=$NEW_EMAIL" \
  --data-urlencode "expiry=$NEW_EXPIRY" \
  --data-urlencode "address=Test Address" \
  --data-urlencode "latitude=" \
  --data-urlencode "longitude=" \
  --data-urlencode "olt=OLT-TEST-1" \
  --data-urlencode "olt_port=3" \
  --data-urlencode "master_box=MBX-9" \
  --data-urlencode "db_box=DBX-9" \
  --data-urlencode "db_port=7" \
  --data-urlencode "onu_serial=SN-TEST-0001" \
  --data-urlencode "vlan=42" \
  --data-urlencode "plan_id=6" \
  --data-urlencode "branch_id=5" \
  --data-urlencode "connection_type=pppoe" \
  --data-urlencode "static_ip=" \
  --data-urlencode "router_nas_id=" \
  --data-urlencode "password=" \
  "$BASE/user_edit.php?user=$TARGET")
echo "POST http=$CODE"
echo "--- result banner ---"
grep -oE 'Customer updated successfully!|Error: [^<]{0,120}' /tmp/edit_out.html | head -3
echo "--- any PHP error? ---"
grep -oE 'Fatal error[^<]{0,120}|Warning:[^<]{0,120}|Uncaught[^<]{0,120}' /tmp/edit_out.html | head -3

echo
echo "=== 6. verify in database ==="
runuser -u www-data -- php deploy/email_edit_test.php show

echo
echo "=== 7. partial POST (no email/expiry keys) must NOT wipe data ==="
curl -s -b "$JAR" -o /dev/null \
  --data-urlencode "csrf_token=$ETOKEN" \
  --data-urlencode "save_user=1" \
  --data-urlencode "username=$TARGET" \
  --data-urlencode "full_name=Email Test User" \
  --data-urlencode "phone=9800000001" \
  --data-urlencode "address=Test Address" \
  --data-urlencode "latitude=" \
  --data-urlencode "longitude=" \
  --data-urlencode "olt=OLT-TEST-1" \
  --data-urlencode "olt_port=3" \
  --data-urlencode "master_box=MBX-9" \
  --data-urlencode "db_box=DBX-9" \
  --data-urlencode "db_port=7" \
  --data-urlencode "onu_serial=SN-TEST-0001" \
  --data-urlencode "vlan=42" \
  --data-urlencode "plan_id=6" \
  --data-urlencode "branch_id=5" \
  --data-urlencode "connection_type=pppoe" \
  --data-urlencode "static_ip=" \
  --data-urlencode "router_nas_id=" \
  --data-urlencode "password=" \
  "$BASE/user_edit.php?user=$TARGET"
runuser -u www-data -- php deploy/email_edit_test.php show

echo
echo "=== 8. cleanup ==="
runuser -u www-data -- php deploy/email_edit_test.php teardown
runuser -u www-data -- php deploy/smoke_admin.php delete
rm -f "$JAR"
