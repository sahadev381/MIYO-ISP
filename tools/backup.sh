#!/usr/bin/env bash
# =============================================================================
# ISP System — full backup (database + application + configs)
# Usage: sudo bash tools/backup.sh [destination-dir]
# Default destination: /var/backups/isp-system/YYYY-MM-DD_HHMMSS/
# Add to cron for daily backups:
#   0 2 * * * root /opt/isp-system-installer/tools/backup.sh >/dev/null 2>&1
# =============================================================================
set -Eeuo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Run as root"; exit 1; }

CREDS=/root/isp-system-credentials.txt
[ -f "$CREDS" ] && { set -a; . "$CREDS"; set +a; }
DB_NAME="${DB_NAME:-radius}"
DB_USER="${DB_USER:-radius}"
APP_DIR="${APP_DIR:-/var/www/html/isp-system}"
DEST="${1:-/var/backups/isp-system/$(date +%Y-%m-%d_%H%M%S)}"
mkdir -p "$DEST"

echo "Backing up to $DEST"
export MYSQL_PWD="${DB_PASS:-}"
mysqldump -h 127.0.0.1 -u "$DB_USER" --single-transaction --routines --triggers \
          "$DB_NAME" > "$DEST/database.sql"
unset MYSQL_PWD
gzip -f "$DEST/database.sql"

tar -czf "$DEST/app.tar.gz" -C "$APP_DIR" \
    --exclude='./logs/*' --exclude='./backups/*' .
tar -czf "$DEST/configs.tar.gz" \
    /var/www/db_credentials.php \
    /root/isp-system-credentials.txt \
    /etc/apache2/sites-available/isp-system.conf \
    /etc/nginx/sites-available/genieacs \
    /etc/freeradius/3.0/mods-available/sql \
    /etc/freeradius/3.0/clients.conf \
    /etc/freeradius/3.0/sites-available/default \
    /etc/freeradius/3.0/mods-config/sql/main/mysql/queries.conf \
    /etc/cron.d/isp-system /etc/sudoers.d/isp-freeradius \
    /etc/sudoers.d/isp-portal-ssl /opt/genieacs/genieacs.env 2>/dev/null || true

chmod -R 600 "$DEST"
echo "Backup complete: $(du -sh "$DEST" | cut -f1)"
echo "Restore DB:  gunzip -c $DEST/database.sql.gz | mysql -u $DB_USER -p $DB_NAME"
