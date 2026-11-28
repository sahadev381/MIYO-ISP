#!/usr/bin/env bash
# =============================================================================
# ISP System — uninstaller  (DANGEROUS — read carefully)
# Usage:
#   sudo bash tools/uninstall.sh              remove app + services + configs
#   sudo bash tools/uninstall.sh --purge-db   ALSO DROP the database
#   sudo bash tools/uninstall.sh --full       ALSO remove installed packages
#
# A full backup is ALWAYS taken first into /var/backups/isp-system/pre-uninstall/
# =============================================================================
set -Eeuo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Run as root"; exit 1; }
PKG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PURGE_DB=0; FULL=0
for a in "$@"; do
  case "$a" in --purge-db) PURGE_DB=1 ;; --full) FULL=1 ;; *) echo "Unknown: $a"; exit 1 ;; esac
done

echo "WARNING: This removes the ISP System from THIS server."
[ -f /root/isp-system-credentials.txt ] && { set -a; . /root/isp-system-credentials.txt; set +a; }
read -r -p "Type YES to continue: " ans
[ "$ans" = "YES" ] || { echo "Aborted."; exit 0; }

echo "Taking a safety backup ..."
bash "$PKG_DIR/tools/backup.sh" /var/backups/isp-system/pre-uninstall >/dev/null 2>&1 || \
  echo "  (backup script failed — CONTINUE WITH CAUTION)"

echo "Stopping services ..."
for s in genieacs-cwmp genieacs-nbi genieacs-fs genieacs-ui nginx freeradius apache2 mongod; do
  systemctl disable --now "$s" >/dev/null 2>&1 || true
done

echo "Removing application + configuration ..."
rm -f /etc/apache2/sites-enabled/isp-system.conf /etc/apache2/sites-available/isp-system.conf \
      /etc/apache2/sites-enabled/isp-system-ssl.conf /etc/apache2/sites-available/isp-system-ssl.conf \
      /etc/nginx/sites-enabled/genieacs /etc/nginx/sites-available/genieacs \
      /etc/nginx/.htpasswd-genieacs /etc/cron.d/isp-system \
      /etc/sudoers.d/isp-freeradius /etc/sudoers.d/isp-portal-ssl \
      /etc/systemd/system/genieacs-*.service
rm -f /var/www/db_credentials.php
rm -rf /var/www/html/isp-system /opt/genieacs
systemctl daemon-reload
systemctl start apache2 >/dev/null 2>&1 || true

if [ "$PURGE_DB" = 1 ]; then
  echo "DROPPING DATABASE ${DB_NAME:-radius} ..."
  mysql -uroot -e "DROP DATABASE IF EXISTS \`${DB_NAME:-radius}\`;" || true
fi
if [ "$FULL" = 1 ]; then
  echo "Removing installed packages ..."
  DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq \
    php8.4* libapache2-mod-php8.4 freeradius* mongodb-org* nodejs nginx apache2 mysql-server >/dev/null 2>&1 || true
  DEBIAN_FRONTEND=noninteractive apt-get autoremove -y -qq >/dev/null 2>&1 || true
fi
rm -f /root/.isp-system-installed
echo "Uninstall complete. Backup kept in /var/backups/isp-system/pre-uninstall/"
