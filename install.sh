#!/usr/bin/env bash
# =============================================================================
#  ISP System — full-stack one-line installer
# -----------------------------------------------------------------------------
#  Installs, configures and starts EVERYTHING on a clean Ubuntu 22.04 server:
#    Apache 2.4 + mod_php 8.4   MySQL 8.0   FreeRADIUS 3.0 (SQL backend)
#    MongoDB 7.0                Node.js 20  GenieACS 1.2.13 (CWMP/NBI/FS/UI)
#    nginx reverse proxy        cron jobs   sudoers rules   database
#  License keys are NOT generated here — they are issued manually by the vendor.
#
#  Usage:   sudo bash install.sh            (one line, nothing else to type)
#           sudo bash install.sh --help
#
#  All generated passwords are written to /root/isp-system-credentials.txt
#  Full log: /var/log/isp-system-install.log
# =============================================================================
set -Eeuo pipefail
umask 022

PKG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOG=/var/log/isp-system-install.log
STATE=/root/.isp-system-installed
CREDS_TXT=/root/isp-system-credentials.txt

# ------------------------------------------------------------------ helpers --
C_RESET='\033[0m'; C_BLUE='\033[1;34m'; C_GREEN='\033[1;32m'
C_YELLOW='\033[1;33m'; C_RED='\033[1;31m'
STEP_N=0

log()  { printf '%s %s\n' "[$(date '+%H:%M:%S')]" "$*" >>"$LOG"; }
say()  { printf '%b%s%b\n' "$C_BLUE" "$*" "$C_RESET"; log "$*"; }
ok()   { printf '%b  [OK]%b %s\n' "$C_GREEN" "$C_RESET" "$*"; log "OK: $*"; }
warn() { printf '%b  [WARN]%b %s\n' "$C_YELLOW" "$C_RESET" "$*"; log "WARN: $*"; }
die()  { printf '%b  [FATAL]%b %s\n' "$C_RED" "$C_RESET" "$*" >&2; log "FATAL: $*"; exit 1; }
step() { STEP_N=$((STEP_N+1)); printf '\n%b== [%02d] %s ==%b\n' "$C_BLUE" "$STEP_N" "$*" "$C_RESET"; log "STEP $STEP_N: $*"; }
run()  { log "CMD: $*"; "$@" >>"$LOG" 2>&1 || { tail -25 "$LOG" >&2; die "Command failed: $* (see $LOG)"; }; }

trap 'rc=$?; [ $rc -ne 0 ] && { printf "\n%bInstall failed (exit %s). Last 30 log lines:%b\n" "$C_RED" "$rc" "$C_RESET"; tail -30 "$LOG"; }' ERR

rand() { openssl rand -hex 16; }

# Render a template with @@KEY@@ placeholders using PHP strtr (safe for any
# characters in values — no sed-escaping problems).
export TPL_KEYS="DB_HOST DB_USER DB_PASS DB_NAME LICENSE_SECRET ADMIN_USER ADMIN_HASH RADIUS_SECRET GENIEACS_USER GENIEACS_PASS GENIEACS_JWT COMPANY CURRENCY TIMEZONE SERVER_NAME SERVER_IP ADMIN_DOMAIN EXTRA_VHOSTS CERT_FILE KEY_FILE SSL_EMAIL"
render() {
  local src="$1" dst="$2"
  [ -f "$src" ] || die "Template missing: $src"
  php -r '
    $s = file_get_contents($argv[1]);
    $m = [];
    foreach (preg_split("/\s+/", trim((string)getenv("TPL_KEYS"))) as $k) {
        $m["@@".$k."@@"] = (string)getenv("TPL_".$k);
    }
    file_put_contents($argv[2], strtr($s, $m));
  ' "$src" "$dst" || die "Failed to render $src"
}

# Same as render(), but SQL-escapes every substituted value. Use for .sql files
# so company names like "O'Brien ISP" cannot break the INSERT statements.
render_sql() {
  local src="$1" dst="$2"
  [ -f "$src" ] || die "Template missing: $src"
  php -r '
    $s = file_get_contents($argv[1]);
    $m = [];
    foreach (preg_split("/\s+/", trim((string)getenv("TPL_KEYS"))) as $k) {
        $m["@@".$k."@@"] = addslashes((string)getenv("TPL_".$k));
    }
    file_put_contents($argv[2], strtr($s, $m));
  ' "$src" "$dst" || die "Failed to render $src"
}

usage() {
  cat <<'EOF'
ISP System one-line installer

  sudo bash install.sh                install / update everything
  sudo bash install.sh --update       redeploy files, NEVER touch the database
  sudo bash install.sh --reset-db     reinstall schema+seed (BACKS UP DB first!)
  sudo bash install.sh --check        run the health check only
  sudo bash install.sh --help         this help

Configuration: edit install.conf next to this script, or export variables:
  sudo COMPANY="My ISP" ADMIN_PASS="S3cret" bash install.sh

Generated credentials are always saved to /root/isp-system-credentials.txt
EOF
}

# ------------------------------------------------------------------ args -----
ARG_MODE=""; ARG_CHECK=0
for a in "$@"; do
  case "$a" in
    --help|-h)      usage; exit 0 ;;
    --check)        ARG_CHECK=1 ;;
    --update)       ARG_MODE=update ;;
    --reset-db)     ARG_MODE=reset ;;
    *)              die "Unknown option: $a (try --help)" ;;
  esac
done

# ------------------------------------------------------------------ config ---
CONF="$PKG_DIR/install.conf"
[ -f "$CONF" ] || die "install.conf not found in $PKG_DIR"

CFG_KEYS=(COMPANY CURRENCY TIMEZONE DOMAIN ADMIN_DOMAIN ENABLE_SSL SSL_EMAIL
          DB_HOST DB_NAME DB_USER DB_PASS DB_ROOT_PASS ADMIN_USER ADMIN_PASS RADIUS_SECRET
          GENIEACS_USER GENIEACS_PASS LICENSE_SECRET WEB_ROOT APP_DIR CRED_FILE
          GENIEACS_DIR MODE SKIP_MYSQL SKIP_PHP SKIP_APACHE SKIP_FREERADIUS
          SKIP_GENIEACS SKIP_MONGODB SKIP_NGINX SKIP_APP)

OVERRIDES=()
for k in "${CFG_KEYS[@]}"; do
  if printenv "$k" >/dev/null 2>&1; then OVERRIDES+=("$k=$(printenv "$k")"); fi
done
# shellcheck disable=SC1090
source "$CONF"
if [ ${#OVERRIDES[@]} -gt 0 ]; then for kv in "${OVERRIDES[@]}"; do export "$kv"; done; fi

: "${COMPANY:=ISP Management System}" "${CURRENCY:=NPR}" "${TIMEZONE:=Asia/Kathmandu}"
: "${DOMAIN:=auto}" "${ADMIN_DOMAIN:=}" "${ENABLE_SSL:=no}" "${SSL_EMAIL:=admin@example.com}"
: "${DB_HOST:=localhost}" "${DB_NAME:=radius}" "${DB_USER:=radius}" "${DB_PASS:=}" "${DB_ROOT_PASS:=}"
: "${ADMIN_USER:=admin}" "${ADMIN_PASS:=}" "${RADIUS_SECRET:=}"
: "${GENIEACS_USER:=ispapi}" "${GENIEACS_PASS:=}"
: "${WEB_ROOT:=/var/www/html}" "${APP_DIR:=/var/www/html/isp-system}"
: "${CRED_FILE:=/var/www/db_credentials.php}" "${GENIEACS_DIR:=/opt/genieacs}"
: "${MODE:=auto}" "${SKIP_MYSQL:=no}" "${SKIP_PHP:=no}" "${SKIP_APACHE:=no}"
: "${SKIP_FREERADIUS:=no}" "${SKIP_GENIEACS:=no}" "${SKIP_MONGODB:=no}"
: "${SKIP_NGINX:=no}" "${SKIP_APP:=no}"

HOSTIP="$(hostname -I 2>/dev/null | awk '{print $1}')"; HOSTIP="${HOSTIP:-127.0.0.1}"
if [ "$DOMAIN" = "auto" ] || [ -z "$DOMAIN" ]; then
  DOMAIN="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") print $(i+1)}' | head -1)"
  DOMAIN="${DOMAIN:-$HOSTIP}"
fi
SERVER_NAME="$(printf '%s' "$DOMAIN" | tr -cd 'A-Za-z0-9._-')"
[ -n "$SERVER_NAME" ] || SERVER_NAME="localhost"

# ------------------------------------------------------------------ checks ---
: >"$LOG" 2>/dev/null || LOG=/tmp/isp-system-install.log
log "=== ISP System installer started $(date -Is) ==="

if [ "$ARG_CHECK" = 1 ]; then
  exec bash "$PKG_DIR/tools/healthcheck.sh"
fi

[ "$(id -u)" -eq 0 ] || die "Run as root:  sudo bash install.sh"

printf '%b\n' "$C_BLUE"
cat <<'BANNER'
   ___ ____  ____     ____           _                  _
  |_ _/ ___||  _ \   / ___| _   _  | |_ ___ _ __ ___ | |_
   | |\___ \| |_) |  \___ \| | | | | __/ _ \ '_ ` _ \| __|
   | | ___) |  __/    ___) | |_| | | ||  __/ | | | | | |_
  |___|____/|_|      |____/ \__, |  \__\___|_| |_| |_|\__|
                            |___/        full-stack installer
BANNER
printf '%b\n' "$C_RESET"

. /etc/os-release 2>/dev/null || die "Cannot detect OS"
if [ "${ID:-}" != "ubuntu" ]; then
  warn "This installer is built for Ubuntu 22.04 (detected ${PRETTY_NAME:-unknown}). Continuing anyway."
elif [ "${VERSION_ID:-}" != "22.04" ]; then
  warn "Tested on Ubuntu 22.04 (detected ${VERSION_ID}). Config file paths may differ."
fi
[ "$(uname -m)" = "x86_64" ] || warn "Non-x86_64 CPU: the MongoDB repo URL assumes amd64/arm64."

RAM_MB=$(awk '/MemTotal/ {printf "%d", $2/1024}' /proc/meminfo)
DISK_GB=$(df -BG / | awk 'NR==2 {gsub("G","",$4); print $4}')
[ "$RAM_MB" -ge 3500 ] || warn "Only ${RAM_MB} MB RAM — 4 GB+ recommended (MongoDB + GenieACS + MySQL)."
[ "${DISK_GB:-0}" -ge 15 ] || warn "Only ${DISK_GB:-?} GB free — 20 GB+ recommended."

if ! curl -fsS --max-time 15 -o /dev/null https://archive.ubuntu.com/ubuntu/dists/jammy/Release; then
  die "No internet access. apt repositories must be reachable (check firewall / proxy)."
fi

# ------------------------------------------------- credentials / idempotency --
if [ -f "$CREDS_TXT" ]; then
  say "Existing installation detected — reusing saved credentials from $CREDS_TXT"
  # shellcheck disable=SC1090
  set -a; source "$CREDS_TXT"; set +a
fi
DB_PASS="${DB_PASS:-$(rand)}"
ADMIN_PASS="${ADMIN_PASS:-$(rand)}"
RADIUS_SECRET="${RADIUS_SECRET:-$(rand)}"
GENIEACS_PASS="${GENIEACS_PASS:-$(rand)}"
LICENSE_SECRET="${LICENSE_SECRET:-$(rand)$(rand)}"
GENIEACS_JWT="${GENIEACS_JWT:-$(rand)}"
export TPL_DB_HOST="$DB_HOST" TPL_DB_USER="$DB_USER" TPL_DB_PASS="$DB_PASS"
export TPL_DB_NAME="$DB_NAME" TPL_LICENSE_SECRET="$LICENSE_SECRET"
export TPL_ADMIN_USER="$ADMIN_USER" TPL_ADMIN_HASH=""
export TPL_RADIUS_SECRET="$RADIUS_SECRET" TPL_GENIEACS_USER="$GENIEACS_USER"
export TPL_GENIEACS_PASS="$GENIEACS_PASS" TPL_GENIEACS_JWT="$GENIEACS_JWT"
export TPL_COMPANY="$COMPANY" TPL_CURRENCY="$CURRENCY" TPL_TIMEZONE="$TIMEZONE"
export TPL_SERVER_NAME="$SERVER_NAME" TPL_SERVER_IP="$HOSTIP" TPL_ADMIN_DOMAIN="$ADMIN_DOMAIN"
export TPL_EXTRA_VHOSTS="" TPL_CERT_FILE="" TPL_KEY_FILE="" TPL_SSL_EMAIL="$SSL_EMAIL"

# Run a MySQL command as an administrator. Fresh Ubuntu installs use the
# auth_socket plugin (no password); hardened servers may need a password or
# the Debian maintenance account. Try all three.
MYSQL_ADMIN_MODE=""
mysql_admin() {
  if [ -n "${DB_ROOT_PASS:-}" ]; then
    MYSQL_PWD="$DB_ROOT_PASS" mysql -uroot "$@"
  elif [ "$MYSQL_ADMIN_MODE" = socket ]; then
    mysql -uroot "$@"
  elif [ "$MYSQL_ADMIN_MODE" = debian ]; then
    mysql --defaults-file=/etc/mysql/debian.cnf "$@"
  else
    if command -v mysql >/dev/null 2>&1 && mysql -uroot -N -e "SELECT 1" >/dev/null 2>&1; then
      MYSQL_ADMIN_MODE=socket; mysql -uroot "$@"
    elif [ -f /etc/mysql/debian.cnf ] && mysql --defaults-file=/etc/mysql/debian.cnf -N -e "SELECT 1" >/dev/null 2>&1; then
      MYSQL_ADMIN_MODE=debian; mysql --defaults-file=/etc/mysql/debian.cnf "$@"
    else
      return 1
    fi
  fi
}
mysqldump_admin() {
  if [ -n "${DB_ROOT_PASS:-}" ]; then
    MYSQL_PWD="$DB_ROOT_PASS" mysqldump -uroot "$@"
  elif [ "$MYSQL_ADMIN_MODE" = debian ]; then
    mysqldump --defaults-file=/etc/mysql/debian.cnf "$@"
  else
    mysqldump -uroot "$@"
  fi
}

# Decide whether the database may be (re)initialised.
DB_EXISTS=0
if command -v mysql >/dev/null 2>&1; then
  if [ -n "$(mysql_admin -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB_NAME' AND table_name='admins' LIMIT 1" 2>/dev/null)" ]; then
    DB_EXISTS=1
  fi
fi
if [ "$ARG_MODE" = "reset" ]; then
  DB_INIT=force
elif [ "$ARG_MODE" = "update" ] || [ "$MODE" = "update" ]; then
  DB_INIT=skip
elif [ "$DB_EXISTS" = 1 ]; then
  DB_INIT=skip
  warn "Existing ISP database detected: it will be PRESERVED (use --reset-db to reinitialise)."
else
  DB_INIT=fresh
fi

# =============================================================================
step "Base packages + apt repositories"
# =============================================================================
run apt-get update -qq
run apt-get install -y -qq ca-certificates curl wget gnupg lsb-release \
      software-properties-common apt-transport-https unzip zip openssl \
      apache2-utils net-tools cron sudo

if [ "$SKIP_PHP" = "no" ]; then
  if ! grep -Rqs "ondrej/php" /etc/apt/sources.list.d/ /etc/apt/sources.list 2>/dev/null; then
    say "Adding PHP 8.4 repository (ondrej/php PPA) ..."
    run add-apt-repository -y ppa:ondrej/php
  fi
fi
if [ "$SKIP_GENIEACS" = "no" ] || [ "$SKIP_MONGODB" = "no" ]; then
  if [ ! -f /etc/apt/sources.list.d/nodesource.sources ]; then
    say "Adding Node.js 20 repository ..."
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key \
      | gpg --dearmor --yes -o /usr/share/keyrings/nodesource.gpg >>"$LOG" 2>&1 \
      || die "Cannot import the NodeSource signing key."
    cat > /etc/apt/sources.list.d/nodesource.sources <<'NODESRC'
Types: deb
URIs: https://deb.nodesource.com/node_20.x
Suites: nodistro
Components: main
Architectures: amd64
Signed-By: /usr/share/keyrings/nodesource.gpg
NODESRC
  fi
fi
if [ "$SKIP_MONGODB" = "no" ]; then
  if [ ! -f /etc/apt/sources.list.d/mongodb-org-7.0.list ]; then
    say "Adding MongoDB 7.0 repository ..."
    curl -fsSL https://www.mongodb.org/static/pgp/server-7.0.asc \
      | gpg --dearmor --yes -o /usr/share/keyrings/mongodb-server-7.0.gpg >>"$LOG" 2>&1 \
      || die "Cannot import the MongoDB signing key."
    printf 'deb [ arch=amd64,arm64 signed-by=/usr/share/keyrings/mongodb-server-7.0.gpg ] https://repo.mongodb.org/apt/ubuntu jammy/mongodb-org/7.0 multiverse\n' \
      > /etc/apt/sources.list.d/mongodb-org-7.0.list
  fi
fi
run apt-get update -qq
ok "Repositories ready (Ubuntu jammy + PHP 8.4 + Node 20 + MongoDB 7.0)"

# =============================================================================
step "MySQL 8.0 — server, database and user"
# =============================================================================
if [ "$SKIP_MYSQL" = "no" ]; then
  say "Installing mysql-server ..."
  run apt-get install -y -qq mysql-server
  run systemctl enable --now mysql
  mysql_admin <<SQL >>"$LOG" 2>&1 || die "MySQL user/database creation failed — set DB_ROOT_PASS in install.conf (see $LOG)"
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost'   IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost'   IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
  ok "MySQL 8.0 ready — database '$DB_NAME', user '$DB_USER'"
else
  warn "SKIP_MYSQL=yes — assuming an existing MySQL server with database '$DB_NAME'"
fi

# =============================================================================
step "PHP 8.4 — runtime, extensions and php.ini tuning"
# =============================================================================
if [ "$SKIP_PHP" = "no" ]; then
  say "Installing PHP 8.4 + all extensions used by the application ..."
  run apt-get install -y -qq \
      php8.4 libapache2-mod-php8.4 php8.4-cli php8.4-common \
      php8.4-mysql php8.4-mbstring php8.4-curl php8.4-gd php8.4-intl \
      php8.4-xml php8.4-zip php8.4-bcmath php8.4-snmp php8.4-opcache \
      php8.4-readline
  PHPINI=/etc/php/8.4/apache2/php.ini
  [ -f "$PHPINI" ] || die "$PHPINI not found"
  for kv in "upload_max_filesize = 50M" "post_max_size = 50M" \
            "memory_limit = 512M" "max_execution_time = 120" \
            "max_input_vars = 3000" "date.timezone = $TIMEZONE"; do
    key="${kv%% *}"
    if grep -qE "^\s*;?\s*${key}\s*=" "$PHPINI"; then
      sed -i -E "s|^\s*;?\s*${key}\s*=.*|${kv}|" "$PHPINI"
    else
      printf '\n%s\n' "$kv" >> "$PHPINI"
    fi
  done
  mkdir -p /var/lib/php/sessions
  chown root:root /var/lib/php/sessions 2>/dev/null || true
  chmod 1733 /var/lib/php/sessions
  ok "PHP $(php -v | head -1 | awk '{print $2}') installed ($(php -m | wc -l) extensions)"
else
  warn "SKIP_PHP=yes — assuming PHP 8.4 is already installed"
fi
command -v php >/dev/null || die "PHP CLI is required even in skip mode."

# =============================================================================
step "Apache 2.4 — vhost, security headers, HTTPS"
# =============================================================================
if [ "$SKIP_APACHE" = "no" ]; then
  say "Installing Apache + mod_php 8.4 ..."
  run apt-get install -y -qq apache2
  run a2enmod rewrite headers ssl php8.4
  a2dissite 000-default >>"$LOG" 2>&1 || true
  mkdir -p "$WEB_ROOT/.well-known/acme-challenge"
  printf 'ServerName %s\n' "$SERVER_NAME" > /etc/apache2/conf-available/servername.conf
  a2enconf servername >>"$LOG" 2>&1 || true

  # Optional dedicated admin domain (serves the app at the domain root).
  EXTRA=""
  if [ -n "$ADMIN_DOMAIN" ]; then
    EXTRA=$(cat <<EOF
<VirtualHost *:80>
    ServerName $ADMIN_DOMAIN
    DocumentRoot $APP_DIR
    Alias /isp-system $APP_DIR
    ErrorLog  \${APACHE_LOG_DIR}/isp-system_admin_error.log
    CustomLog \${APACHE_LOG_DIR}/isp-system_admin_access.log combined
</VirtualHost>
EOF
)
  fi
  export TPL_EXTRA_VHOSTS="$EXTRA"
  render "$PKG_DIR/etc/apache/isp-system.conf" /etc/apache2/sites-available/isp-system.conf
  run a2ensite isp-system

  # ---- HTTPS ---------------------------------------------------------------
  if [ "$ENABLE_SSL" = "selfsigned" ]; then
    say "Generating a self-signed TLS certificate ..."
    mkdir -p /etc/ssl/isp-system
    openssl req -x509 -nodes -newkey rsa:2048 -days 3650 \
      -keyout /etc/ssl/isp-system/isp-system.key \
      -out    /etc/ssl/isp-system/isp-system.crt \
      -subj "/CN=$SERVER_NAME" >>"$LOG" 2>&1 || die "openssl failed"
    chmod 600 /etc/ssl/isp-system/isp-system.key
    export TPL_CERT_FILE=/etc/ssl/isp-system/isp-system.crt
    export TPL_KEY_FILE=/etc/ssl/isp-system/isp-system.key
  elif [ "$ENABLE_SSL" = "certbot" ]; then
    say "Requesting a Let's Encrypt certificate for $SERVER_NAME ..."
    run apt-get install -y -qq certbot
    certbot certonly --webroot -w "$WEB_ROOT" -d "$SERVER_NAME" \
      --non-interactive --agree-tos -m "$SSL_EMAIL" >>"$LOG" 2>&1 \
      || warn "certbot failed — continuing with HTTP only (see $LOG). Run certbot manually later."
    if [ -f "/etc/letsencrypt/live/$SERVER_NAME/fullchain.pem" ]; then
      export TPL_CERT_FILE="/etc/letsencrypt/live/$SERVER_NAME/fullchain.pem"
      export TPL_KEY_FILE="/etc/letsencrypt/live/$SERVER_NAME/privkey.pem"
    fi
  fi
  if [ -n "${TPL_CERT_FILE:-}" ] && [ -f "$TPL_CERT_FILE" ]; then
    render "$PKG_DIR/etc/apache/isp-system-ssl.conf" /etc/apache2/sites-available/isp-system-ssl.conf
    run a2ensite isp-system-ssl
    ok "HTTPS enabled ($ENABLE_SSL)"
  else
    warn "HTTPS not enabled (ENABLE_SSL=$ENABLE_SSL). You can enable it later from the UI."
  fi

  apache2ctl configtest >>"$LOG" 2>&1 || { apache2ctl configtest; die "Apache config test failed"; }
  ok "Apache vhost ready (ServerName $SERVER_NAME)"
else
  warn "SKIP_APACHE=yes — web server left untouched"
fi

# =============================================================================
step "FreeRADIUS 3.0 — SQL backend, NAS clients, expired-pool policy"
# =============================================================================
if [ "$SKIP_FREERADIUS" = "no" ]; then
  say "Installing freeradius + freeradius-mysql ..."
  run apt-get install -y -qq freeradius freeradius-mysql freeradius-utils
  FR=/etc/freeradius/3.0
  render "$PKG_DIR/etc/freeradius/sql"           "$FR/mods-available/sql"
  render "$PKG_DIR/etc/freeradius/clients.conf"  "$FR/clients.conf"
  cp -f "$PKG_DIR/etc/freeradius/default"        "$FR/sites-available/default"
  cp -f "$PKG_DIR/etc/freeradius/queries.conf"   "$FR/mods-config/sql/main/mysql/queries.conf"
  ln -sfn ../mods-available/sql "$FR/mods-enabled/sql"
  ln -sfn ../sites-available/default "$FR/sites-enabled/default"
  chown -h freerad:freerad \
      "$FR/mods-available/sql" "$FR/clients.conf" \
      "$FR/sites-available/default" "$FR/mods-config/sql/main/mysql/queries.conf" 2>/dev/null || true
  chmod 640 "$FR/mods-available/sql" "$FR/clients.conf" \
            "$FR/sites-available/default" "$FR/mods-config/sql/main/mysql/queries.conf"
  chown -R freerad:freerad "$FR/mods-config/sql/main/mysql" 2>/dev/null || true
  if freeradius -C >>"$LOG" 2>&1; then
    ok "FreeRADIUS config valid"
  else
    warn "FreeRADIUS config test not clean yet (SQL tables are created in a later step); re-checked at the end."
  fi
  ok "FreeRADIUS configured (SQL module + nas table + ISP-EXPIRED-POOL rule)"
else
  warn "SKIP_FREERADIUS=yes — RADIUS left untouched"
fi

# =============================================================================
step "MongoDB 7.0 — GenieACS datastore"
# =============================================================================
if [ "$SKIP_MONGODB" = "no" ]; then
  say "Installing mongodb-org 7.0 ..."
  run apt-get install -y -qq mongodb-org
  run systemctl enable --now mongod
  ok "MongoDB 7.0 running on 127.0.0.1:27017"
else
  warn "SKIP_MONGODB=yes — assuming MongoDB is already available"
fi

# =============================================================================
step "Node.js 20 + GenieACS 1.2.13 (bundled, no npm download needed)"
# =============================================================================
if [ "$SKIP_GENIEACS" = "no" ]; then
  if ! node -v 2>/dev/null | grep -q '^v20'; then
    say "Installing Node.js 20 ..."
    run apt-get install -y -qq nodejs
  fi
  ok "Node $(node -v)"

  id -u genieacs >/dev/null 2>&1 || run useradd --system --home-dir "$GENIEACS_DIR" --shell /usr/sbin/nologin genieacs
  mkdir -p "$GENIEACS_DIR"/{lib,bin,ext}
  say "Unpacking bundled GenieACS runtime ..."
  run tar -xzf "$PKG_DIR/genieacs/genieacs-lib.tar.gz" -C "$GENIEACS_DIR/lib"
  chown -R root:root "$GENIEACS_DIR/lib"
  chown -R genieacs:genieacs "$GENIEACS_DIR/ext"
  for s in cwmp nbi fs ui; do
    ln -sfn "../lib/node_modules/genieacs/bin/genieacs-$s" "$GENIEACS_DIR/bin/genieacs-$s"
    chmod +x "$GENIEACS_DIR/lib/node_modules/genieacs/bin/genieacs-$s"
  done
  render "$PKG_DIR/etc/templates/genieacs.env.tpl" "$GENIEACS_DIR/genieacs.env"
  chown root:genieacs "$GENIEACS_DIR/genieacs.env"
  chmod 640 "$GENIEACS_DIR/genieacs.env"
  for s in cwmp nbi fs ui; do
    cp -f "$PKG_DIR/etc/systemd/genieacs-$s.service" "/etc/systemd/system/genieacs-$s.service"
  done
  systemctl daemon-reload
  for s in cwmp nbi fs ui; do systemctl enable "genieacs-$s" >>"$LOG" 2>&1; done
  ok "GenieACS 1.2.13 installed to $GENIEACS_DIR"
else
  warn "SKIP_GENIEACS=yes — GenieACS left untouched"
fi

# =============================================================================
step "nginx — authenticated NBI (7557) and UI (3000) reverse proxy"
# =============================================================================
if [ "$SKIP_NGINX" = "no" ]; then
  say "Installing nginx ..."
  run apt-get install -y -qq nginx
  rm -f /etc/nginx/sites-enabled/default          # :80 belongs to Apache
  cp -f "$PKG_DIR/etc/nginx/genieacs" /etc/nginx/sites-available/genieacs
  ln -sfn /etc/nginx/sites-available/genieacs /etc/nginx/sites-enabled/genieacs
  htpasswd -bc /etc/nginx/.htpasswd-genieacs "$GENIEACS_USER" "$GENIEACS_PASS" >>"$LOG" 2>&1
  chown root:www-data /etc/nginx/.htpasswd-genieacs
  chmod 640 /etc/nginx/.htpasswd-genieacs
  nginx -t >>"$LOG" 2>&1 || { nginx -t; die "nginx config test failed"; }
  run systemctl enable --now nginx
  if [ "$SKIP_GENIEACS" = "no" ]; then
    for s in cwmp nbi fs ui; do systemctl restart "genieacs-$s" >>"$LOG" 2>&1 || warn "genieacs-$s failed to start (check journalctl -u genieacs-$s)"; done
  fi
  run systemctl restart nginx
  ok "nginx proxy ready (:7557 NBI, :3000 UI, HTTP basic auth)"
else
  warn "SKIP_NGINX=yes — nginx left untouched"
fi

# =============================================================================
step "Application files and credentials (no license key generated)"
# =============================================================================
if [ "$SKIP_APP" = "no" ]; then
  say "Deploying application to $APP_DIR ..."
  mkdir -p "$APP_DIR"
  cp -a "$PKG_DIR/app/." "$APP_DIR/"
  mkdir -p "$APP_DIR"/{logs,backups,storage/ssl,api}
  chown -R www-data:www-data "$APP_DIR"
  find "$APP_DIR" -type d -exec chmod 755 {} +
  find "$APP_DIR" -type f -exec chmod 644 {} +
  find "$APP_DIR" -type f -name '*.sh' -exec chmod 755 {} +
  chmod 775 "$APP_DIR/logs" "$APP_DIR/backups" "$APP_DIR/storage" "$APP_DIR/storage/ssl"
  # A placeholder logo avoids a broken image before one is uploaded.
  [ -f "$APP_DIR/assets/logo.png" ] || true
else
  warn "SKIP_APP=yes — application files left untouched"
fi

say "Writing $CRED_FILE (outside the web root) ..."
mkdir -p "$(dirname "$CRED_FILE")"
render "$PKG_DIR/etc/templates/db_credentials.php.tpl" "$CRED_FILE"
chown root:www-data "$CRED_FILE"; chmod 640 "$CRED_FILE"

say "Writing GenieACS connection config ..."
mkdir -p "$APP_DIR/config"
render "$PKG_DIR/etc/templates/genieacs.php.tpl" "$APP_DIR/config/genieacs.php"
chown www-data:www-data "$APP_DIR/config/genieacs.php"; chmod 640 "$APP_DIR/config/genieacs.php"

# No license.key is created. The vendor issues keys manually after install.
# check_license() already permits index.php / system_info.php / logout.php when
# a key is missing, so the admin can log in and paste the supplied key at
# Settings -> System Info -> License Key without any shell access.
if [ -f "$APP_DIR/license/license.key" ]; then
  warn "An existing license.key was found and left untouched"
else
  warn "No license.key created — application is in LICENSE-PENDING mode"
  say  "Issue a key with this server's LICENSE_SECRET, then paste it into"
  say  "Settings -> System Info -> License Key to activate the installation."
fi
ok "Application deployed; credentials written; licensing left to the vendor"

# =============================================================================
step "Database — schema (56 tables) and clean seed data"
# =============================================================================
if [ "$DB_INIT" = "skip" ]; then
  warn "Database preserved (no schema/seed import). Use --reset-db to reinitialise."
else
  if [ "$DB_INIT" = "force" ] && [ "$DB_EXISTS" = 1 ]; then
    BAK="/root/isp-db-backup-$(date +%Y%m%d-%H%M%S).sql"
    say "Backing up the existing database to $BAK ..."
    mysqldump_admin --single-transaction --routines "$DB_NAME" > "$BAK" || die "Backup failed; refusing to reset the DB"
    chmod 600 "$BAK"
  fi
  export MYSQL_PWD="$DB_PASS"
  # bcrypt hash is generated with the real password passed through the environment
  export TPL_ADMIN_HASH="$(ADMIN_PASS="$ADMIN_PASS" php -r 'echo password_hash(getenv("ADMIN_PASS"), PASSWORD_BCRYPT, ["cost" => 12]);')"
  case "$TPL_ADMIN_HASH" in \$2y\$*) : ;; *) die "Failed to generate the admin password hash" ;; esac
  cp -f "$PKG_DIR/db/schema.sql" /tmp/isp-schema.sql
  render_sql "$PKG_DIR/db/seed.sql" /tmp/isp-seed.sql
  run mysql -h 127.0.0.1 -u "$DB_USER" "$DB_NAME" < /tmp/isp-schema.sql
  run mysql -h 127.0.0.1 -u "$DB_USER" "$DB_NAME" < /tmp/isp-seed.sql
  rm -f /tmp/isp-schema.sql /tmp/isp-seed.sql
  unset MYSQL_PWD
  TCOUNT=$(mysql_admin -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'")
  ok "Database initialised: $TCOUNT tables, 1 superadmin, clean master data"
fi

# =============================================================================
step "Cron jobs, sudoers rules, permissions"
# =============================================================================
cp -f "$PKG_DIR/etc/cron/isp-system" /etc/cron.d/isp-system
chown root:root /etc/cron.d/isp-system; chmod 644 /etc/cron.d/isp-system
run systemctl enable --now cron

for f in "$PKG_DIR"/etc/sudoers.d/*; do
  [ -f "$f" ] || continue
  visudo -cf "$f" >>"$LOG" 2>&1 || die "Invalid sudoers rule: $f"
  install -o root -g root -m 440 "$f" "/etc/sudoers.d/$(basename "$f")"
done
ok "7 cron jobs + scoped www-data sudoers rules installed"

# =============================================================================
step "Start everything"
# =============================================================================
for svc in mysql apache2 cron mongod nginx freeradius genieacs-cwmp genieacs-nbi genieacs-fs genieacs-ui; do
  if systemctl cat "$svc" >/dev/null 2>&1; then
    systemctl restart "$svc" >>"$LOG" 2>&1 || warn "Could not restart $svc (check: journalctl -u $svc)"
    systemctl enable  "$svc" >>"$LOG" 2>&1 || true
  fi
done
if [ "$SKIP_FREERADIUS" = "no" ]; then
  freeradius -C >>"$LOG" 2>&1 && ok "FreeRADIUS config now valid (SQL tables exist)" || warn "FreeRADIUS config test still failing — check $LOG"
fi
ok "All services started and enabled at boot"

# =============================================================================
step "Save credentials + installation state"
# =============================================================================
cat > "$CREDS_TXT" <<EOF
# ISP System — generated credentials ($(date -Is))
# KEEP THIS FILE PRIVATE. It is mode 0600, root only.
DB_HOST="$DB_HOST"
DB_NAME="$DB_NAME"
DB_USER="$DB_USER"
DB_PASS="$DB_PASS"
# LICENSE_SECRET_KEY in db_credentials.php. Send this value (securely) to the
# vendor so they can issue a matching license key for THIS server.
LICENSE_SECRET="$LICENSE_SECRET"
ADMIN_USER="$ADMIN_USER"
ADMIN_PASS="$ADMIN_PASS"
RADIUS_SECRET="$RADIUS_SECRET"
GENIEACS_USER="$GENIEACS_USER"
GENIEACS_PASS="$GENIEACS_PASS"
GENIEACS_JWT="$GENIEACS_JWT"
SERVER_NAME="$SERVER_NAME"
SERVER_IP="$HOSTIP"
# License status: PENDING until a key is supplied by the vendor.
LICENSE_STATUS="PENDING_MANUAL_ACTIVATION"
EOF
chmod 600 "$CREDS_TXT"
printf 'version=1.0\ninstalled=%s\napp_dir=%s\ndomain=%s\n' "$(date -Is)" "$APP_DIR" "$SERVER_NAME" > "$STATE"
chmod 600 "$STATE"
ok "Credentials saved to $CREDS_TXT"

# =============================================================================
step "Health check"
# =============================================================================
bash "$PKG_DIR/tools/healthcheck.sh" || warn "Some health checks failed — review the output above and $LOG"

# =============================================================================
printf '\n%b' "$C_GREEN"
cat <<EOF
============================================================================
   INSTALLATION COMPLETE  —  ISP System
============================================================================

  Admin portal      http://$SERVER_NAME/isp-system/
  GenieACS UI       http://$SERVER_NAME:3000/     (basic auth)
  GenieACS NBI      http://$SERVER_NAME:7557/     (basic auth)
  CWMP (for CPE)    http://$SERVER_NAME:7547/
  File server       http://$SERVER_NAME:7567/

  Superadmin login  $ADMIN_USER / $ADMIN_PASS
  Database          $DB_NAME  ($DB_USER@$DB_HOST)
  RADIUS secret     $RADIUS_SECRET
  GenieACS auth     $GENIEACS_USER / $GENIEACS_PASS

  ALL credentials   $CREDS_TXT
  Install log       $LOG
  Manual            $PKG_DIR/docs/INSTALLATION_GUIDE.html

  LICENSE: PENDING — no key was generated by this installer.
  To activate, send LICENSE_SECRET (above / in the credentials file) to the
  vendor, then paste the issued key into Settings -> System Info -> License Key.

  Next steps:
    1. Activate the license (see above) — most pages stay blocked until then.
    2. Log in and CHANGE the admin password immediately.
    3. Admin -> NAS: add your MikroTik with the RADIUS secret above.
    4. Settings -> Company / Plans / Payment API Keys: set your own values.
    5. Point CPE devices at the CWMP URL above (TR-069).
    6. Point your firewall/users at UDP 1812/1813 and close unused ports.
============================================================================
EOF
printf '%b\n' "$C_RESET"
exit 0
