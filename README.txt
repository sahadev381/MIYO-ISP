================================================================================
  ISP SYSTEM — FULL-STACK INSTALLATION PACKAGE  v1.0
  Ubuntu 22.04 LTS  |  PHP 8.4 + FreeRADIUS 3 + GenieACS 1.2 + MySQL 8 + Mongo 7
================================================================================

ONE LINE TO INSTALL EVERYTHING
------------------------------
Copy this ZIP to the new server, then run:

  unzip -o isp-system-installer-v1.0.zip -d /opt && sudo bash /opt/isp-system-installer/install.sh

That single command installs and configures:
  Apache 2.4 + mod_php 8.4 (15 extensions)   MySQL 8.0 (56-table schema)
  FreeRADIUS 3.0 (SQL backend, NAS clients)   MongoDB 7.0
  Node.js 20 + GenieACS 1.2.13 (bundled)      nginx reverse proxy (NBI/UI)
  ISP System PHP application (3,780+ files)   7 cron jobs + sudoers rules
  Database + superadmin                      All services enabled at boot
  (NO license key is generated — see LICENSING below)

Estimated time: 10-25 minutes. Internet access is required for apt packages.


BEFORE YOU RUN (optional)
-------------------------
  nano /opt/isp-system-installer/install.conf

Set COMPANY, TIMEZONE, DOMAIN, ENABLE_SSL, or supply your own passwords.
Anything left blank is generated randomly and saved to:

  /root/isp-system-credentials.txt     (mode 0600, contains ALL credentials)


DOCUMENTATION
-------------
  docs/INSTALLATION_GUIDE.html   <- open this first (full manual, printable)
  docs/INSTALLATION_GUIDE.md     <- same content in Markdown

Covers: requirements, one-line install, every config option, what gets
installed, first-login checklist, MikroTik/FreeRADIUS setup, GenieACS/TR-069,
HTTPS, services & logs, backup/restore, migration from an existing server,
troubleshooting, uninstall and a security checklist.


USEFUL COMMANDS AFTER INSTALL
-----------------------------
  sudo bash /opt/isp-system-installer/install.sh --check      health check
  sudo bash /opt/isp-system-installer/install.sh --update     redeploy, keep DB
  sudo bash /opt/isp-system-installer/tools/healthcheck.sh    health check
  sudo bash /opt/isp-system-installer/tools/backup.sh         full backup
  php /opt/isp-system-installer/tools/reset_admin.php         reset admin password
  sudo bash /opt/isp-system-installer/tools/uninstall.sh      remove everything


WHAT'S INSIDE
-------------
  install.sh                  the one-line installer
  install.conf                all settings
  app/                        full PHP application (incl. bundled vendor/)
  db/schema.sql               56 tables, no customer data
  db/seed.sql                 clean master data + default superadmin
  genieacs/                   GenieACS 1.2.13 runtime (offline, no npm needed)
  etc/                        Apache / nginx / FreeRADIUS / cron / systemd /
                              sudoers / templates
  tools/                      healthcheck, backup, uninstall, admin reset
  docs/                       installation manual (HTML + Markdown)


PRIVACY / SAFETY
----------------
This is a CLEAN distribution. It contains NO customer records, NO invoices,
NO RADIUS accounting, NO SMTP/SMS/payment-gateway credentials, NO SSL private
keys, NO license.key of any kind, and NO license-key generator.
All new random passwords are generated during installation.


LICENSING — VENDOR ISSUES KEYS MANUALLY
--------------------------------------
This installer does NOT create license/license.key. After install the app is
in LICENSE-PENDING mode: only the login page and System Info are reachable.

  1. On the new server: sudo grep '^LICENSE_SECRET=' /root/isp-system-credentials.txt
  2. Send that value securely to the vendor; they issue a key for this server.
  3. Log in -> Settings -> System Info -> License Key -> paste -> Activate.

Set the same LICENSE_SECRET in install.conf on every server if you want to
pre-generate keys centrally. Never ship the generator or master secret.


DEFAULT URLS
------------
  Admin portal    http://<SERVER_IP>/isp-system/
  GenieACS UI     http://<SERVER_IP>:3000/      (HTTP basic auth)
  GenieACS NBI    http://<SERVER_IP>:7557/      (HTTP basic auth)
  CWMP / TR-069   http://<SERVER_IP>:7547/
  RADIUS          UDP 1812 (auth), 1813 (accounting), 3799 (CoA)

Full log: /var/log/isp-system-install.log
================================================================================
