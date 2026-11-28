#!/usr/bin/env bash
#
# deploy/le_install.sh — Install a Let's Encrypt certificate for the configured
# portal domains and activate the Apache 443 vhost.
#
# Invoked (no-tty, NOPASSWD) by www-data via:
#     sudo -n /var/www/html/isp-system/deploy/le_install.sh
#
# Parameters are read from storage/ssl/le_request.json (written by
# includes/portal.php) so no untrusted data crosses the sudo boundary.
#
# Side-effect-safe: validates with apache2ctl configtest and only reloads Apache
# if the new config is valid; rolls back on failure so Apache never goes down.

set -u

# Run certbot with retries — outbound HTTPS to the ACME API is intermittently
# reset by the network, so a transient "Connection reset by peer" must not abort
# the whole install. Up to 6 attempts, short backoff between them.
run_certbot() {
  local attempt log=/tmp/le_attempt.log
  for attempt in 1 2 3 4 5 6; do
    echo "certbot attempt $attempt ..."
    if certbot "$@" >"$log" 2>&1; then
      return 0
    fi
    echo "  attempt $attempt failed: $(grep -m1 -iE 'error|reset|timeout|aborted' "$log" || echo see "$log")"
    sleep 4
  done
  return 1
}

REQ="/var/www/html/isp-system/storage/ssl/le_request.json"
AVAIL="/etc/apache2/sites-available/isp-system-ssl.conf"

if [ ! -f "$REQ" ]; then
  echo "NO_REQUEST: $REQ missing"
  exit 1
fi

# Ensure certbot is present (install if missing — this script already runs as root).
if ! command -v certbot >/dev/null 2>&1; then
  apt-get update -y >/dev/null 2>&1 || true
  if ! apt-get install -y certbot >/dev/null 2>&1; then
    echo "CERTBOT_INSTALL_FAILED"
    exit 1
  fi
fi

# Parse the JSON request into shell variables (php does the safe escaping).
eval "$(php -r '
$req = json_decode(file_get_contents("/var/www/html/isp-system/storage/ssl/le_request.json"), true);
if (!is_array($req) || empty($req["domains"])) { echo "PARSE_FAIL=1\n"; exit; }
$webroot = $req["webroot"] ?? "/var/www/html";
$email   = $req["email"] ?? "";
$unsafe  = !empty($req["unsafe"]);
$domains = array_values($req["domains"]);
echo "WEBROOT=" . escapeshellarg($webroot) . "\n";
echo "EMAIL=" . escapeshellarg($email) . "\n";
echo "UNSAFE=" . ($unsafe ? "1" : "0") . "\n";
echo "FIRSTDOMAIN=" . escapeshellarg($domains[0]) . "\n";
echo "DOMAINS=(" . implode(" ", array_map("escapeshellarg", $domains)) . ")\n";
')"

if [ "${PARSE_FAIL:-0}" = "1" ]; then
  echo "PARSE_FAIL"
  exit 1
fi

# Make sure the webroot exists and the ACME challenge path is writable.
mkdir -p "$WEBROOT/.well-known/acme-challenge"
chown -R www-data:www-data "$WEBROOT/.well-known" 2>/dev/null || true

# Build the certbot argument list: one -d per domain.
CARGS=()
for d in "${DOMAINS[@]}"; do CARGS+=(-d "$d"); done

EMAILARGS=()
if [ "$UNSAFE" = "1" ]; then
  EMAILARGS=(--register-unsafely-without-email)
else
  EMAILARGS=(--email "$EMAIL")
fi

BASE=(certonly --webroot -w "$WEBROOT" "${CARGS[@]}" \
      --non-interactive --agree-tos --no-eff-email --keep-until-expiring --rsa-key-size 2048)

# If an existing certificate already covers one of our domains, we must --expand
# (replace it with the new set) instead of refusing. A fresh install has none.
EXPAND=""
for d in "${DOMAINS[@]}"; do
  if certbot certificates 2>/dev/null | grep -qw "$d"; then
    EXPAND="--expand"
    break
  fi
done
if [ -n "$EXPAND" ]; then
  BASE+=("$EXPAND")
fi

# Determine the certificate name certbot will actually use. When expanding an
# existing cert, certbot KEEPS THE OLD name (it does NOT rename the live/ dir to
# the new first domain). If we blindly assumed the dir equals $FIRSTDOMAIN we
# would look for the cert in the wrong place and fail with CERT_MISSING. So we
# look up the real name from `certbot certificates`; a fresh install has none and
# defaults to $FIRSTDOMAIN.
CERT_NAME="$FIRSTDOMAIN"
for d in "${DOMAINS[@]}"; do
  existing=$(certbot certificates 2>/dev/null | awk -v dom="$d" '
    /Certificate Name:/ { name=$NF; next }
    /Domains:/ {
      for (i=1;i<=NF;i++) if ($i==dom) { print name; exit }
    }')
  if [ -n "$existing" ]; then
    CERT_NAME="$existing"
    break
  fi
done
BASE+=(--cert-name "$CERT_NAME")

# 1) Dry-run (staging) validates the flow without consuming production rate limits.
if ! run_certbot "${BASE[@]}" --dry-run "${EMAILARGS[@]}"; then
  echo "DRYRUN_FAILED"; tail -n 25 /tmp/le_attempt.log; exit 1
fi

# 2) Real issuance (retried internally by run_certbot).
if ! run_certbot "${BASE[@]}" "${EMAILARGS[@]}"; then
  echo "ISSUE_FAILED"; tail -n 25 /tmp/le_attempt.log; exit 1
fi

# Locate the issued certificate (use the real cert name, not the first domain —
# they differ when expanding an existing cert).
LIVE="/etc/letsencrypt/live/$CERT_NAME"
CERT="$LIVE/fullchain.pem"
KEY="$LIVE/privkey.pem"
if [ ! -f "$CERT" ] || [ ! -f "$KEY" ]; then
  echo "CERT_MISSING: $CERT"; exit 1
fi

# Build the ServerAlias list (all domains after the first).
SERVALIAS=""
for ((i = 1; i < ${#DOMAINS[@]}; i++)); do
  SERVALIAS="$SERVALIAS ${DOMAINS[$i]}"
done
SERVALIAS="${SERVALIAS# }"
SALINE=""
if [ -n "$SERVALIAS" ]; then
  SALINE="    ServerAlias $SERVALIAS"
fi

# Write the 443 vhost pointing at the Let's Encrypt certificate.
cat > "$AVAIL" <<VHOST
<VirtualHost *:443>
    ServerName $FIRSTDOMAIN
$SALINE
    DocumentRoot /var/www/html
    SSLEngine on
    SSLCertificateFile $CERT
    SSLCertificateKeyFile $KEY
    <Directory "/var/www/html/isp-system">
        AllowOverride All
        Require all granted
        Options -Indexes +FollowSymLinks
    </Directory>
    ErrorLog \${APACHE_LOG_DIR}/isp-system_ssl_error.log
    CustomLog \${APACHE_LOG_DIR}/isp-system_ssl_access.log combined
</VirtualHost>
VHOST

a2enmod ssl >/dev/null 2>&1 || true
a2ensite isp-system-ssl >/dev/null 2>&1 || true

if apache2ctl configtest >/dev/null 2>&1; then
  systemctl reload apache2 && echo "LE_OK: Let's Encrypt certificate installed and Apache reloaded"
  exit 0
else
  rm -f "$AVAIL"
  a2dissite isp-system-ssl >/dev/null 2>&1 || true
  systemctl reload apache2 >/dev/null 2>&1 || true
  echo "CONFIGTEST_FAILED"
  exit 1
fi
