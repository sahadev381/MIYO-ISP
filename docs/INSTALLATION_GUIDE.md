# ISP System — Installation Manual

**Version 1.0 · Full-stack, one-line installer**
Target platform: **Ubuntu 22.04 LTS (x86_64)**

---

## Table of contents

1. [What is in this package](#1-what-is-in-this-package)
2. [Requirements](#2-requirements)
3. [One-line installation](#3-one-line-installation)
4. [Configuration reference](#4-configuration-reference)
5. [What the installer does](#5-what-the-installer-does)
6. [Installed components, versions and ports](#6-installed-components-versions-and-ports)
7. [First login and post-install checklist](#7-first-login-and-post-install-checklist)
8. [FreeRADIUS / MikroTik setup](#8-freeradius--mikrotik-setup)
9. [GenieACS / TR-069 setup](#9-genieacs--tr-069-setup)
10. [HTTPS / SSL](#10-https--ssl)
11. [Services, logs and cron jobs](#11-services-logs-and-cron-jobs)
12. [Backup, restore and updates](#12-backup-restore-and-updates)
13. [Migrating data from an existing server](#13-migrating-data-from-an-existing-server)
14. [Troubleshooting](#14-troubleshooting)
15. [Uninstall](#15-uninstall)
16. [Security checklist](#16-security-checklist)
17. [Appendix: package layout & API endpoints](#17-appendix-package-layout--api-endpoints)

---

## 1. What is in this package

A complete, portable distribution of the ISP Management System. It contains the
whole PHP application, a clean empty database schema, all system configuration
files and a bundled GenieACS runtime — so the only thing the new server needs is
Internet access for `apt`; **no npm/composer downloads and no production data or
secrets are included**.

| Path | Contents |
|---|---|
| `install.sh` | The one-line installer (installs everything) |
| `install.conf` | All editable settings |
| `app/` | Full PHP application (3,780+ files, including `vendor/`) |
| `db/schema.sql` | 56 `CREATE TABLE` statements — **no customer data** |
| `db/seed.sql` | Clean master data: 1 superadmin, roles, plans, ticket subjects, default settings |
| `genieacs/genieacs-lib.tar.gz` | GenieACS 1.2.13 runtime (pure JavaScript, offline install) |
| `etc/apache/` | Apache vhost + optional HTTPS vhost templates |
| `etc/nginx/` | GenieACS NBI/UI reverse proxy with HTTP basic auth |
| `etc/freeradius/` | `sql`, `clients.conf`, `default` site and the custom `queries.conf` (ISP-EXPIRED-POOL) |
| `etc/cron/` | The 7 application cron jobs |
| `etc/systemd/` | 4 GenieACS service units |
| `etc/sudoers.d/` | Scoped `www-data` sudo rules (restart RADIUS, run SSL scripts) |
| `etc/templates/` | `db_credentials.php`, `genieacs.php`, `genieacs.env` templates |
| `tools/` | `healthcheck.sh`, `backup.sh`, `uninstall.sh`, `reset_admin.php` |
| `docs/` | This manual (Markdown + printable HTML) |

**What is deliberately NOT included:** customer records, RADIUS accounting,
invoices, activity/audit logs, SMTP/SMS/gateway credentials, SSL private keys,
portal domain settings, any `license.key`, or **any license-key generator**.
This installer does **not** create a license. The vendor issues keys manually
after installation — see [§7 First login](#7-first-login-and-post-install-checklist).

---

## 2. Requirements

| Item | Minimum | Recommended |
|---|---|---|
| OS | Ubuntu **22.04 LTS** (jammy), x86_64 | same, fully updated |
| CPU / RAM | 2 vCPU / 4 GB | 4 vCPU / 8 GB |
| Disk | 20 GB free | 40 GB+ SSD |
| Access | `root` or `sudo` | fresh, clean server |
| Network | outbound HTTPS (apt repos, PPA, NodeSource, MongoDB) | static public IP |
| DNS | optional | domain name pointing at the server for HTTPS |

**Ports used**

| Port | Proto | Service | Exposure |
|---|---|---|---|
| 80 / 443 | TCP | Apache (admin + customer + cashdesk portals) | Public |
| 1812 / 1813 | UDP | FreeRADIUS auth / accounting | NAS devices only |
| 3799 | UDP | RADIUS CoA / disconnect (session kick) | NAS devices only |
| 7547 | TCP | GenieACS CWMP (TR-069 CPE) | CPE devices |
| 7567 | TCP | GenieACS file server (firmware) | CPE devices |
| 7557 | TCP | GenieACS NBI (nginx + basic auth) | Internal / app only |
| 3000 | TCP | GenieACS UI (nginx + basic auth) | Admin only |
| 3306 | TCP | MySQL | localhost only |
| 27017 | TCP | MongoDB | localhost only |
| 8728 | TCP | MikroTik API (outbound from app) | NAS devices |

> If a firewall (ufw / cloud security group) is active, open only the ports
> you need. 3306, 27017, 7557 and 3000 should **never** be public.

---

## 3. One-line installation

Copy the ZIP to the new server, then run **one command**:

```bash
unzip -o isp-system-installer-v1.0.zip -d /opt && sudo bash /opt/isp-system-installer/install.sh
```

That's it. The script installs and configures PHP 8.4, Apache, MySQL 8.0,
FreeRADIUS 3.0, MongoDB 7.0, Node.js 20, GenieACS 1.2.13, nginx, cron jobs,
the database, the application and all service units — then runs a health check
and prints your credentials.

> **No license key is created.** The installer writes only the server-side
> `LICENSE_SECRET_KEY`. The application stays in **license-pending** mode until
> the vendor issues a key and it is pasted into **Settings → System Info →
> License Key**. Login and System Info remain reachable while a key is missing.

Prefer to review settings first? Still one line:

```bash
unzip -o isp-system-installer-v1.0.zip -d /opt && nano /opt/isp-system-installer/install.conf && sudo bash /opt/isp-system-installer/install.sh
```

**With options, without editing any file:**

```bash
sudo COMPANY="My ISP Ltd" ADMIN_PASS="ChangeMe123!" ENABLE_SSL=selfsigned bash /opt/isp-system-installer/install.sh
```

Other useful invocations:

```bash
sudo bash install.sh --help        # show all options
sudo bash install.sh --check       # health check only
sudo bash install.sh --update      # redeploy files, NEVER touch the database
sudo bash install.sh --reset-db    # rebuild schema+seed (backs up the DB first)
```

The install takes roughly **10–25 minutes** depending on network speed.
Full log: `/var/log/isp-system-install.log`.

---

## 4. Configuration reference

Edit `install.conf` before running, or export the same variable names.
Anything left blank for a password is generated with `openssl rand` and saved
to `/root/isp-system-credentials.txt` (mode `0600`).

| Variable | Default | Meaning |
|---|---|---|
| `COMPANY` | `ISP Management System` | Company name in UI, invoices, templates |
| `CURRENCY` | `NPR` | Currency code |
| `TIMEZONE` | `Asia/Kathmandu` | PHP + system timezone |
| `DOMAIN` | `auto` | Public FQDN/IP; `auto` detects the default-route IP |
| `ADMIN_DOMAIN` | *(empty)* | Optional dedicated admin domain (app served at `/`) |
| `ENABLE_SSL` | `no` | `no` \| `selfsigned` \| `certbot` |
| `SSL_EMAIL` | `admin@example.com` | Let's Encrypt contact (only for `certbot`) |
| `DB_HOST` / `DB_NAME` / `DB_USER` | `localhost` / `radius` / `radius` | MySQL connection |
| `DB_PASS` | *(generated)* | MySQL password (used by PHP **and** FreeRADIUS) |
| `DB_ROOT_PASS` | *(empty)* | MySQL **root** password. Leave blank on a normal Ubuntu install — the installer falls back to `auth_socket`, then `/etc/mysql/debian.cnf`. Set it only if root uses password auth and neither fallback works. |
| `ADMIN_USER` / `ADMIN_PASS` | `admin` / *(generated)* | Initial superadmin |
| `RADIUS_SECRET` | *(generated)* | Shared secret for `clients.conf` + local NAS row |
| `GENIEACS_USER` / `GENIEACS_PASS` | `ispapi` / *(generated)* | Basic-auth for NBI + UI |
| `LICENSE_SECRET` | *(generated)* | `LICENSE_SECRET_KEY` written to `db_credentials.php`. Send it (securely) to the vendor so they can issue a key for this server. Set the same value on every server to allow centrally pre-generated keys. **No key is generated by the installer.** |
| `WEB_ROOT` / `APP_DIR` | `/var/www/html` / `/var/www/html/isp-system` | Install paths |
| `CRED_FILE` | `/var/www/db_credentials.php` | Credentials **outside** the web root |
| `GENIEACS_DIR` | `/opt/genieacs` | GenieACS runtime |
| `MODE` | `auto` | `auto` \| `fresh` \| `update` |
| `SKIP_*` | `no` | Skip one subsystem (`MYSQL`, `PHP`, `APACHE`, `FREERADIUS`, `GENIEACS`, `MONGODB`, `NGINX`, `APP`) for split-server setups |

> The application hard-codes `/var/www/html/isp-system` in a few CLI/SSL helper
> scripts. Keep `APP_DIR` at its default unless you are prepared to update those.

---

## 5. What the installer does

1. **Preflight** — root check, OS/CPU/RAM/disk check, Internet check.
2. **Repositories** — ondrej/php PPA (PHP 8.4), NodeSource (Node 20), MongoDB 7.0.
3. **MySQL 8.0** — installs, enables, creates the `radius` database + user
   (`localhost` and `127.0.0.1` grants).
4. **PHP 8.4** — installs all 15 extensions used by the app + `libapache2-mod-php8.4`;
   tunes `php.ini` (50 MB uploads, 512 MB memory, timezone).
5. **Apache 2.4** — enables `rewrite`, `headers`, `ssl`, `php8.4`; writes a generic
   vhost, security headers, protected `logs/`, `backups/`, `license/`, `storage/`
   directories; optionally enables HTTPS.
6. **FreeRADIUS 3.0** — installs `freeradius-mysql`, writes the SQL module config,
   `clients.conf`, the `default` site and the custom `queries.conf` containing the
   **ISP-EXPIRED-POOL** rule; enables the `sql` module and `read_clients = yes`.
7. **MongoDB 7.0** — installs and enables `mongod`, bound to `127.0.0.1`.
8. **Node.js 20 + GenieACS 1.2.13** — creates the `genieacs` system user, unpacks
   the **bundled** runtime, writes `genieacs.env` (random JWT secret), installs
   the 4 systemd units.
9. **nginx** — installs, disables the default `:80` site (Apache owns it), enables
   the authenticated proxy on `7557` (NBI) and `3000` (UI), creates `.htpasswd`.
10. **Application** — copies 3,780+ files, fixes ownership/permissions, creates
    writable `logs/`, `backups/`, `storage/ssl/`.
11. **Credentials (no license)** — writes `/var/www/db_credentials.php`
    (root:www-data 0640) with the per-server `LICENSE_SECRET_KEY` and writes
    `config/genieacs.php`. **It does not create `license/license.key`** and the
    package ships no generator. The app is left in license-pending mode.
12. **Database** — imports `schema.sql` (56 tables) and `seed.sql`
    (superadmin with a bcrypt hash, 5 system settings, default roles, customer
    types, 18 sample plans, ticket subjects, 1 branch, 1 localhost NAS,
    sanitised `system_config`).
13. **Automation** — installs `/etc/cron.d/isp-system` (7 jobs), scoped sudoers
    rules, enables `cron`.
14. **Start-up** — restarts and enables all 10 services, re-validates FreeRADIUS.
15. **Credentials file** — writes `/root/isp-system-credentials.txt` (0600).
16. **Health check** — services, ports, DB, HTTP endpoints, RADIUS reply. A
    missing/inactive license is reported as a **warning**, not a failure.

**Idempotent / safe re-run:** if the database already contains an `admins`
table, the installer **preserves it** automatically and only redeploys code +
configs. Use `--reset-db` (with an automatic timestamped `mysqldump` backup) if
you really want to start over.

---

## 6. Installed components, versions and ports

| Component | Version | Notes |
|---|---|---|
| Ubuntu | 22.04 LTS (jammy) | Target OS |
| Apache | 2.4.52 | mod_php (not FPM) |
| PHP | **8.4.x** | bcmath, curl, gd, intl, mbstring, mysqli, mysql, snmp, xml, zip, opcache |
| MySQL | 8.0.x | utf8mb4, `radius` database |
| FreeRADIUS | 3.0.26 | `rlm_sql_mysql`, SQL-backed auth + accounting |
| MongoDB | 7.0.x | GenieACS datastore |
| Node.js | 20.x | GenieACS runtime |
| GenieACS | 1.2.13 | CWMP 7547, FS 7567, NBI 17557→7557, UI 13000→3000 |
| nginx | 1.18 | Basic-auth reverse proxy for NBI + UI |

Application PHP dependencies (`phpoffice/phpspreadsheet`, `twilio/sdk`) are
**pre-bundled** in `app/vendor/` — Composer is not needed at install time.

---

## 7. First login and post-install checklist

At the end, the installer prints a summary. All values are also in:

```
/root/isp-system-credentials.txt
```

Open `http://<SERVER_IP>/isp-system/` and log in with `ADMIN_USER` / `ADMIN_PASS`.
While no license key is installed, only the login page and **System Info**
remain reachable — that is intentional, so you can activate without shell access.

### Activating the license (required, vendor-issued)

The installer **never generates a license key**. To activate:

**Step 1 — read the per-server secret on the new server:**

```bash
sudo grep '^LICENSE_SECRET=' /root/isp-system-credentials.txt
```

It is identical to `LICENSE_SECRET_KEY` in `/var/www/db_credentials.php`.

**Step 2 — send that value securely to the vendor.** They issue a key for this
server's secret and the agreed expiry date, then send it back to you.

**Step 3 — activate in the app.** Log in, open
**Settings → System Info → License Key → Update**, paste the full key and
choose **Activate License**. The page validates the key with the same decoder
the boot-time gate uses and rolls back automatically if anything fails.

**Step 4 — reload.** All pages are now unlocked. `tools/healthcheck.sh` will
show the license checks as `PASS` instead of `WARN`.

A key only decrypts on the server whose `LICENSE_SECRET_KEY` matches the secret
used to issue it. If you manage several servers and prefer to pre-generate keys
centrally, set the **same** `LICENSE_SECRET` in `install.conf` on every server
before installing. Never ship the generator or the master secret with the ZIP.

Immediately afterwards:

- [ ] **Activate the license** using the steps above (do this first — most pages
      stay blocked until then).
- [ ] **Change the superadmin password** (Profile / Admin → Edit).
- [ ] **Settings → Company**: set your company name, logo, address, support contacts.
- [ ] **Settings → Plans**: edit or replace the 18 sample packages (name, speed,
      validity, `price_1m/3m/6m/12m`).
- [ ] **Settings → Payment API Keys**: enter your eSewa / Khalti merchant
      credentials. Until a gateway is enabled, the renewal API correctly returns
      `bad_gateway`.
- [ ] **Settings → Notifications**: SMTP / SMS / HTTP provider. Shipped with all
      notifications **off** so a new server cannot send stray messages.
- [ ] **Settings → Portal & Domains**: set your domains and access mode. Left
      empty on install, so nothing is locked down by accident.
- [ ] **Admin → NAS**: add each MikroTik / NAS with the RADIUS secret (see §8).
- [ ] **Admin → Users / Roles**: create operators with least-privilege roles.
- [ ] Configure **TR-069 / GenieACS** (see §9) and point CPE at the CWMP URL.
- [ ] Enable **HTTPS** (see §10) and restrict the firewall.
- [ ] Schedule `tools/backup.sh` and test a restore.

---

## 8. FreeRADIUS / MikroTik setup

The installer creates a `localhost` client for testing. Add each real NAS from
the UI (**Admin → NAS**) or directly into the `nas` table — FreeRADIUS loads
clients from that table because `read_clients = yes`.

**On the MikroTik:**

```
/radius
add address=<SERVER_IP> secret=<RADIUS_SECRET> service=ppp,login \
    authentication-port=1812 accounting-port=1813 timeout=3s

/ppp aaa
set use-radius=yes accounting=yes

# Allow incoming CoA / disconnect (session kick)
/radius incoming
set accept=yes port=3799
```

**Verify from the server:**

```bash
echo "User-Name = testuser, User-Password = testpass" | \
  radclient -x 127.0.0.1:1812 auth "$RADIUS_SECRET"
```

An `Access-Reject` is a **healthy** result for a non-existent user — it proves
FreeRADIUS parsed the request and reached MySQL. `radclient` timing out means a
firewall or service problem.

**Custom behaviour shipped in `queries.conf`:** the `authorize_reply_query`
returns `Framed-Pool := EXPIRED` for customers whose `expiry <= CURDATE()`, so
expired users are put into a walled-garden pool instead of being rejected. Create
an IP pool named `EXPIRED` on the NAS for this to work.

**Config test / restart:**

```bash
freeradius -C              # validate configuration
systemctl restart freeradius
journalctl -u freeradius -f
```

---

## 9. GenieACS / TR-069 setup

| Endpoint | URL | Auth |
|---|---|---|
| CWMP (CPE connects here) | `http://<SERVER_IP>:7547/` | none (device serial/basic) |
| File server (firmware) | `http://<SERVER_IP>:7567/` | none |
| NBI (API used by the PHP app) | `http://<SERVER_IP>:7557/` | HTTP basic `GENIEACS_USER` / `GENIEACS_PASS` |
| Operator UI | `http://<SERVER_IP>:3000/` | HTTP basic, then GenieACS login |

The PHP app is pre-wired to the NBI at `http://127.0.0.1:7557` in
`app/config/genieacs.php`. The four services run as the `genieacs` user and are
managed by systemd:

```bash
systemctl status genieacs-cwmp genieacs-nbi genieacs-fs genieacs-ui
journalctl -u genieacs-cwmp -f
```

On each ONT/router, set the ACS URL to `http://<SERVER_IP>:7547/`. Devices will
appear in the GenieACS UI. First-time UI access may ask you to create a GenieACS
UI account — that account is separate from the ISP System admin login.

Extension scripts (provisioning hooks) go in `/opt/genieacs/ext/` (owned by
`genieacs`). The `GENIEACS_UI_JWT_SECRET` in `/opt/genieacs/genieacs.env` is
random per install.

---

## 10. HTTPS / SSL

Three options:

**A. During install** — set in `install.conf`:
```ini
ENABLE_SSL="selfsigned"     # immediate HTTPS with a local certificate
# or
ENABLE_SSL="certbot"        # free Let's Encrypt certificate
DOMAIN="portal.myisp.com"   # MUST already resolve to this server
SSL_EMAIL="admin@myisp.com"
```

**B. From the app UI** — **Settings → Portal & Domains** has built-in SSL
automation. The installer has already installed the required sudoers rules for
`deploy/le_install.sh` and `deploy/ssl_apply.sh`.

**C. Manually with certbot:**
```bash
sudo certbot certonly --webroot -w /var/www/html -d portal.myisp.com
# then point /etc/apache2/sites-available/isp-system-ssl.conf at:
#   /etc/letsencrypt/live/portal.myisp.com/fullchain.pem
#   /etc/letsencrypt/live/portal.myisp.com/privkey.pem
sudo a2ensite isp-system-ssl && sudo systemctl reload apache2
```

Renewals are automatic (`/etc/cron.d/certbot`); the vhost always serves
`/.well-known/acme-challenge` from `/var/www/html`.

---

## 11. Services, logs and cron jobs

```bash
# Status of everything
sudo bash /opt/isp-system-installer/tools/healthcheck.sh

# Individual services
systemctl status apache2 mysql freeradius mongod nginx \
                  genieacs-cwmp genieacs-nbi genieacs-fs genieacs-ui
```

**Logs**

| What | Where |
|---|---|
| Installer | `/var/log/isp-system-install.log` |
| PHP errors | `/var/www/html/isp-system/logs/php_errors.log` |
| Apache | `/var/log/apache2/isp-system_*_error.log` |
| Cron jobs | `/var/www/html/isp-system/logs/cron_*.log` |
| FreeRADIUS | `/var/log/freeradius/radius.log`, `journalctl -u freeradius` |
| GenieACS | `journalctl -u genieacs-cwmp` (and `-nbi`, `-fs`, `-ui`) |
| nginx | `/var/log/nginx/error.log` |
| MongoDB | `/var/log/mongodb/mongod.log` |

**Cron jobs** (`/etc/cron.d/isp-system`, all run as `www-data`)

| Schedule | Job | Purpose |
|---|---|---|
| every minute | `cron_clear_stale_sessions.php` | let users reconnect after NAS reboot |
| every minute | `cron_mac_lock.php` | bind live sessions to the connected MAC |
| every 2 min | `cron_static_online.php` | static-IP online detection |
| every 5 min | `cron_fup.php` | Fair Usage Policy engine |
| every 10 min | `cron_block_expired.php` | reject expired customers |
| 03:00 daily | `cron_backup.php` | automatic DB backup (14-day retention) |
| 09:15 daily | `cron_notify_expiry.php` | expiry / expired notifications |

---

## 12. Backup, restore and updates

```bash
# Full backup: DB + app + all configs
sudo bash /opt/isp-system-installer/tools/backup.sh
# -> /var/backups/isp-system/YYYY-MM-DD_HHMMSS/
```

Suggested daily cron:
```
0 2 * * * root /opt/isp-system-installer/tools/backup.sh >/dev/null 2>&1
```

**Restore the database:**
```bash
gunzip -c /var/backups/isp-system/<stamp>/database.sql.gz | \
  mysql -u radius -p radius
```
**Restore the application:**
```bash
tar -xzf /var/backups/isp-system/<stamp>/app.tar.gz -C /var/www/html/isp-system
chown -R www-data:www-data /var/www/html/isp-system
```

**Re-run the installer safely** (code/config refresh, database preserved):
```bash
sudo bash /opt/isp-system-installer/install.sh --update
```

**Reinitialise a database** (makes a backup first):
```bash
sudo bash /opt/isp-system-installer/install.sh --reset-db
```

**Reset a lost admin password:**
```bash
php /opt/isp-system-installer/tools/reset_admin.php
```

**Lost or expired license:** no generator ships with this package. Read the
server's `LICENSE_SECRET` from `/root/isp-system-credentials.txt`, request a
new key from the vendor, and paste it into **Settings → System Info → License
Key**. Copying a `license.key` from another server will not work.

---

## 13. Migrating data from an existing server

The shipped ZIP is a **clean install** — it contains no customer records. To
move an existing installation:

1. On the **old** server, take a full data dump:
   ```bash
   mysqldump -u radius -p --single-transaction --routines --triggers radius \
     > /tmp/isp-data.sql
   ```
2. On the **new** server, install with this ZIP.
3. Import the data dump **into the same 56-table schema**. Because the schema is
   identical, you can either import the whole dump (it contains `DROP TABLE` +
   `CREATE TABLE` + `INSERT`) or only the data:
   ```bash
   mysql -u radius -p radius < /tmp/isp-data.sql
   ```
4. Copy user-uploaded assets (`assets/`, `storage/`, `backups/`) with `scp`.
5. Request a **new vendor-issued license** for the new server's `LICENSE_SECRET`
   (from `/root/isp-system-credentials.txt`) and activate it in System Info.
   The old key is bound to the old server's secret and will not decrypt. If you
   set the same `LICENSE_SECRET` in `install.conf` on both servers, the old key
   can be reused.
6. Re-enter SMTP / SMS / payment-gateway credentials in **Settings** — they are
   encrypted with the old server's secret and were deliberately not exported.
7. Update `nas` rows, portal domains and GenieACS NBI settings for the new IP.

---

## 14. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| `No internet access` during preflight | apt repos blocked by firewall/proxy | allow outbound HTTPS; check `curl https://archive.ubuntu.com` |
| `add-apt-repository` fails | `software-properties-common` / PPA unreachable | `apt update; apt install -y software-properties-common`, retry `--update` |
| `ERROR 1045 (28000): Access denied for user 'root'@'localhost'` | MySQL root is password-protected on this host | set `DB_ROOT_PASS` in `install.conf`, or run `sudo mysql -e "ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket;"` |
| `ERROR 1064` while importing `seed.sql` | a company name containing an apostrophe | this build already SQL-escapes template values with `addslashes()`; make sure you are using v1.0 or newer |
| Apache `configtest` fails | another vhost owns `:80` | `a2dissite 000-default; systemctl reload apache2` |
| nginx fails to start with "address already in use" | default nginx site listening on `:80` | `rm /etc/nginx/sites-enabled/default; systemctl restart nginx` |
| FreeRADIUS `rlm_sql_mysql` errors | wrong DB password or tables missing | check `/etc/freeradius/3.0/mods-available/sql`, `freeradius -X` for detail |
| `License Error` / pages blocked before activation | no key yet — expected for a fresh install | follow §7: send `LICENSE_SECRET` to the vendor, then paste the issued key into System Info |
| `Invalid license key` on activation | key issued for a different `LICENSE_SECRET_KEY`, or truncated when copied | re-issue the key with this server's secret; copy the entire base64 string |
| Login page returns 500 | DB credentials / extensions | `tail -50 /var/www/html/isp-system/logs/php_errors.log`; `php -m` |
| Blank pages / HTTP 500 | a missing PHP extension | compare `php -m` with §6; `apt install php8.4-<ext>` |
| GenieACS UI 502 | a `genieacs-*` unit not running | `systemctl status genieacs-ui`; `journalctl -u genieacs-ui -n 50` |
| GenieACS NBI returns 401 from the app | password mismatch between `config/genieacs.php` and `.htpasswd-genieacs` | re-run `install.sh --update` (re-syncs both) |
| CPE devices not appearing | CWMP port blocked / wrong ACS URL | open TCP 7547; check `journalctl -u genieacs-cwmp -f` |
| Users cannot authenticate | NAS secret mismatch / UDP blocked | verify `nas.secret`; open UDP 1812/1813 from the NAS |
| Cron jobs not running | cron disabled / file permissions | `systemctl status cron`; `/etc/cron.d/isp-system` must be root:root 0644 |
| `payment_not_verified` / `bad_gateway` on renewal | no gateway configured | Settings → Payment API Keys → enable eSewa/Khalti |
| Design System changes not applied after save | old release bug — fixed in this build | `includes/header.php` now injects `dsx_render_css()`; just update the app files |

**Diagnostic bundle** to send to support:
```bash
sudo bash tools/healthcheck.sh > /tmp/health.txt 2>&1
tail -100 /var/log/isp-system-install.log >> /tmp/health.txt
tail -100 /var/www/html/isp-system/logs/php_errors.log >> /tmp/health.txt
```

---

## 15. Uninstall

```bash
sudo bash /opt/isp-system-installer/tools/uninstall.sh              # app + configs
sudo bash /opt/isp-system-installer/tools/uninstall.sh --purge-db    # + DROP database
sudo bash /opt/isp-system-installer/tools/uninstall.sh --full        # + remove packages
```

A full backup is always created first in
`/var/backups/isp-system/pre-uninstall/`. The command asks you to type `YES`.

---

## 16. Security checklist

- [ ] Change the generated superadmin password and store credentials offline.
- [ ] Keep `/root/isp-system-credentials.txt` and
      `/var/www/db_credentials.php` at `0600` / `0640` — never in the web root.
- [ ] Treat `LICENSE_SECRET_KEY` as a signing secret: never give the generator
      or a master secret to a customer, and never include them in the ZIP.
- [ ] Restrict 3306, 27017, 7557, 3000 to localhost / VPN with `ufw` or a cloud
      security group.
- [ ] Expose RADIUS UDP 1812/1813/3799 **only** to your NAS IP addresses.
- [ ] Enable HTTPS and redirect HTTP to HTTPS.
- [ ] Rotate `RADIUS_SECRET` and `GENIEACS_PASS` from the defaults if desired
      (update `clients.conf`, the `nas` table, `.htpasswd-genieacs` and
      `config/genieacs.php` together).
- [ ] Set up off-server backups (`tools/backup.sh` + `rsync`/S3).
- [ ] Keep Ubuntu packages patched: `apt update && apt upgrade`.
- [ ] Review `/etc/sudoers.d/isp-*` — the rules are deliberately narrow.

---

## 17. Appendix: package layout & API endpoints

### Machine-to-machine API (Integration Key required)

Both endpoints accept the key as `Authorization: Bearer <key>`,
`Authorization: Basic <base64>`, or `?api_key=<key>`. Create keys in
**Settings → Integration Keys** (supports IP allowlists and per-IP throttling).

**Customer lookup** — `GET/POST /isp-system/api/customer_lookup.php?q=<username|user_code>`
```json
{
  "found": true,
  "customer": {
    "username": "bnp_top_giri1", "user_code": 907469,
    "full_name": "Top Giri", "mobile": "9843043545",
    "plan": { "id": 9, "name": "FTTH 60 Mbps", "validity": 30 },
    "expiry": "2026-10-03", "remaining_days": -35,
    "expired": true, "status": "active", "blocked": 1
  },
  "plans": [{
    "id": 9, "name": "FTTH 60 Mbps", "validity": 30,
    "price_1m": 1150, "price_3m": 3300,
    "price_6m": 6400, "price_12m": 11500
  }]
}
```

**Renewal (2-step)** — `POST /isp-system/api/customer_renew.php`
1. `{"action":"quote","username":"...","months":1,"gateway":"esewa"}`
   → `{ok, ref, username, months, gateway, amount, new_expiry, plan_name}`
2. `{"action":"complete","ref":"REN-...","<gateway callback fields>"}`
   → `{ok, message, ref, new_expiry, amount, duplicate}`

The amount is always recomputed server-side from the plan, the gateway is
verified server-to-server (eSewa v2 HMAC, eSewa ePay v1, Khalti token), and
completion is idempotent. An unverified callback is rejected with
`402 payment_not_verified`.

### Directory layout after install

```
/var/www/db_credentials.php         DB + license secret (outside web root)
/var/www/html/isp-system/           Application
├── api/                            Machine-to-machine endpoints
├── includes/                       Shared PHP libraries
├── config/genieacs.php             GenieACS NBI connection
├── license/license.key             Vendor-issued key (NOT created by installer)
├── logs/ backups/ storage/         Writable runtime directories
└── vendor/                         Bundled Composer dependencies
/opt/genieacs/                      GenieACS runtime (lib, bin, ext, env)
/etc/freeradius/3.0/                RADIUS configuration
/etc/apache2/sites-available/       isp-system.conf (+ -ssl.conf)
/etc/nginx/sites-available/genieacs NBI/UI proxy
/etc/cron.d/isp-system              Cron jobs
/etc/sudoers.d/isp-*                Scoped sudo rules
/root/isp-system-credentials.txt    All generated credentials
/root/.isp-system-installed         Install state marker
```

---

*End of manual · ISP System installer v1.0*
