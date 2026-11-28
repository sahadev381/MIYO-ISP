#!/bin/bash
# invalid_email_test.sh — server-side email validation must reject garbage and keep data
set -u
BASE="http://127.0.0.1/isp-system"
USER="smokecheck"
PASS="SmokeCheck!2026"
TARGET="emailtest01"
JAR=$(mktemp)

TOKEN=$(curl -s -c "$JAR" "$BASE/index.php" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -b "$JAR" -c "$JAR" -o /dev/null -d "login=1&username=$USER&password=$PASS&csrf_token=$TOKEN" "$BASE/index.php"

PAGE=$(curl -s -b "$JAR" "$BASE/user_edit.php?user=$TARGET")
ETOKEN=$(echo "$PAGE" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')

post() {
  curl -s -b "$JAR" -o /tmp/inv.html -w '%{http_code}' \
    --data-urlencode "csrf_token=$ETOKEN" \
    --data-urlencode "save_user=1" \
    --data-urlencode "username=$TARGET" \
    --data-urlencode "full_name=Email Test User" \
    --data-urlencode "phone=9800000001" \
    --data-urlencode "email=$1" \
    --data-urlencode "expiry=2027-06-15" \
    --data-urlencode "address=Test Address" \
    --data-urlencode "latitude=" --data-urlencode "longitude=" \
    --data-urlencode "olt=OLT-TEST-1" --data-urlencode "olt_port=3" \
    --data-urlencode "master_box=MBX-9" --data-urlencode "db_box=DBX-9" \
    --data-urlencode "db_port=7" --data-urlencode "onu_serial=SN-TEST-0001" \
    --data-urlencode "vlan=42" --data-urlencode "plan_id=6" \
    --data-urlencode "branch_id=5" --data-urlencode "connection_type=pppoe" \
    --data-urlencode "static_ip=" --data-urlencode "router_nas_id=" \
    --data-urlencode "password=" \
    "$BASE/user_edit.php?user=$TARGET"
}

echo "=== A. invalid email 'not-an-email' ==="
CODE=$(post "not-an-email")
echo "http=$CODE"
grep -oE 'Invalid email address[^<]{0,60}|Customer updated successfully!|Error: [^<]{0,120}' /tmp/inv.html | head -2
echo "db now:"
runuser -u www-data -- php /var/www/html/isp-system/deploy/email_edit_test.php show | grep -E 'email|expiry'

echo
echo "=== B. empty email (clearing is allowed) ==="
CODE=$(post "")
echo "http=$CODE"
grep -oE 'Invalid email address[^<]{0,60}|Customer updated successfully!|Error: [^<]{0,120}' /tmp/inv.html | head -2
echo "db now:"
runuser -u www-data -- php /var/www/html/isp-system/deploy/email_edit_test.php show | grep -E 'email|expiry'

echo
echo "=== C. valid email again ==="
CODE=$(post "final.check@example.com")
echo "http=$CODE"
grep -oE 'Invalid email address[^<]{0,60}|Customer updated successfully!|Error: [^<]{0,120}' /tmp/inv.html | head -2
echo "db now:"
runuser -u www-data -- php /var/www/html/isp-system/deploy/email_edit_test.php show | grep -E 'email|expiry'

rm -f "$JAR"
