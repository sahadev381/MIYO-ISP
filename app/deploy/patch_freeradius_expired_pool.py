#!/usr/bin/env python3
"""
patch_freeradius_expired_pool.py

Wires "expired customer -> MikroTik EXPIRED pool" into FreeRADIUS 3.0.

Two changes:

1. mods-config/sql/main/mysql/queries.conf
   `authorize_reply_query` gains a UNION that emits
        Framed-Pool := EXPIRED
   for customers whose `expiry` has passed. The extra row carries a very
   high `id` so it is applied last and wins over any per-user Framed-Pool
   already stored in radreply.

2. sites-available/default (authorize section)
   When the reply carries Framed-Pool == EXPIRED, the radcheck
   "Expiration" check-item is dropped from `control` so that rlm_expiration
   further down cannot hard-reject the request. Without this the user would
   be refused instead of being served from the walled-garden pool.

Idempotent and revertible (`--revert`). Timestamped backups are written
next to each file.

Usage:
    sudo python3 patch_freeradius_expired_pool.py
    sudo python3 patch_freeradius_expired_pool.py --revert
"""
import os
import re
import shutil
import sys
import time

SITE = "/etc/freeradius/3.0/sites-available/default"
QUERIES = "/etc/freeradius/3.0/mods-config/sql/main/mysql/queries.conf"

MARKER = "ISP-EXPIRED-POOL"
STAMP = time.strftime("%Y%m%d_%H%M%S")

# ── 1. queries.conf ──────────────────────────────────────────────────────
Q_OLD = """authorize_reply_query = "\\
\tSELECT id, username, attribute, value, op \\
\tFROM ${authreply_table} \\
\tWHERE username = '%{SQL-User-Name}' \\
\tORDER BY id"
"""

Q_NEW = """#
#  ISP-EXPIRED-POOL: expired customers are answered with Framed-Pool=EXPIRED
#  so the MikroTik NAS serves them an address from its "EXPIRED" IP pool
#  (10.10.10.0/24) instead of the normal "ppp" pool (172.15.15.0/24).
#
#  The synthetic row carries id 2000000000 so it sorts last and therefore
#  overrides any Framed-Pool already present in radreply.
#
#  Expired  =  expiry <= today  AND  status <> 'inactive'
#
#  NOTE the "or equal": the expiry date is the FIRST day of loss of service,
#  so a customer whose expiry is today is already expired. This must stay in
#  sync with cron_block_expired.php and with the badge logic in users.php /
#  user_view.php.
#
#  NOTE there is deliberately NO `on_hold` test here. A genuine hold
#  (user_view.php HOLD action) pushes `expiry` ten years out and inserts a
#  radcheck Auth-Type := Reject, so it can never satisfy `expiry <= CURDATE()`
#  and is unaffected by this query. Rows that merely carry on_hold = 1 with a
#  real (past) expiry are legacy/imported data where the hold was never
#  actually applied - excluding them here handed expired customers a normal
#  pool IP, i.e. free service.
#
authorize_reply_query = "\\
\tSELECT id, username, attribute, value, op \\
\tFROM ${authreply_table} \\
\tWHERE username = '%{SQL-User-Name}' \\
\tUNION ALL \\
\tSELECT 2000000000 AS id, '%{SQL-User-Name}' AS username, \\
\t       'Framed-Pool' AS attribute, 'EXPIRED' AS value, ':=' AS op \\
\tFROM customers \\
\tWHERE username = '%{SQL-User-Name}' \\
\t  AND expiry <= CURDATE() \\
\t  AND status <> 'inactive' \\
\tORDER BY id"
"""

# ── 2. sites-available/default ───────────────────────────────────────────
ANCHOR = '\t#  See "Authorization Queries" in mods-available/sql\n\t-sql\n'

S_BLOCK = '''
\t#
\t#  ── ISP-EXPIRED-POOL ────────────────────────────────────────────────
\t#  authorize_reply_query (mods-config/sql/main/mysql/queries.conf) adds
\t#  Framed-Pool := EXPIRED for customers past their expiry date.
\t#
\t#  Those users must NOT be rejected - they are allowed to connect and are
\t#  parked in the MikroTik "EXPIRED" IP pool. Drop the radcheck
\t#  "Expiration" check-item so rlm_expiration below cannot hard-reject
\t#  them. (Suspended / inactive accounts keep their Expiration and are
\t#  still refused.)
\t#
\tif (&reply:Framed-Pool == "EXPIRED") {
\t\tupdate control {
\t\t\t&Expiration !* ANY
\t\t}
\t}
\t#  ── /ISP-EXPIRED-POOL ───────────────────────────────────────────────
'''

# Regex that removes any previously inserted block (old or new wording).
BLOCK_RE = re.compile(
    r"\n\t#\n\t#  \u2500\u2500 ISP-EXPIRED-POOL .*?/ISP-EXPIRED-POOL[^\n]*\n",
    re.S,
)


# Regex that matches the whole patched queries.conf block, whatever wording
# it currently has (original "<" version, "on_hold" version, or current).
Q_BLOCK_RE = re.compile(
    r"#\n#  ISP-EXPIRED-POOL:.*?\tORDER BY id\"\n",
    re.S,
)


def backup(path):
    dst = "%s.bak.%s" % (path, STAMP)
    shutil.copy2(path, dst)
    print("backup: %s" % dst)


def revert():
    changed = False

    with open(SITE, "r", encoding="utf-8") as fh:
        src = fh.read()
    if MARKER in src:
        out = BLOCK_RE.sub("\n", src)
        backup(SITE)
        with open(SITE, "w", encoding="utf-8") as fh:
            fh.write(out)
        print("reverted %s" % SITE)
        changed = True

    with open(QUERIES, "r", encoding="utf-8") as fh:
        src = fh.read()
    if MARKER in src:
        if Q_NEW not in src:
            print("!! queries.conf has marker but not the known block - edit manually")
        else:
            backup(QUERIES)
            with open(QUERIES, "w", encoding="utf-8") as fh:
                fh.write(src.replace(Q_NEW, Q_OLD, 1))
            print("reverted %s" % QUERIES)
            changed = True

    if not changed:
        print("nothing to revert")
    return 0


def apply():
    # ---- queries.conf ----
    with open(QUERIES, "r", encoding="utf-8") as fh:
        q = fh.read()
    if MARKER in q:
        # Replace whatever version is deployed with the current one. Matching
        # the whole block (rather than patching individual lines) keeps the
        # file byte-identical to Q_NEW, which is what --revert relies on.
        q2, n = Q_BLOCK_RE.subn(Q_NEW, q, count=1)
        if n == 0:
            print("!! queries.conf: marker present but block not matched - edit manually")
            return 1
        if q2 != q:
            backup(QUERIES)
            with open(QUERIES, "w", encoding="utf-8") as fh:
                fh.write(q2)
            print("upgraded queries.conf (<= boundary, on_hold exclusion removed)")
        else:
            print("queries.conf already up to date")
    else:
        if Q_OLD not in q:
            print("!! queries.conf: authorize_reply_query not in expected form")
            print("   expected:\n" + Q_OLD)
            return 1
        if q.count(Q_OLD) != 1:
            print("!! queries.conf: anchor not unique")
            return 1
        backup(QUERIES)
        with open(QUERIES, "w", encoding="utf-8") as fh:
            fh.write(q.replace(Q_OLD, Q_NEW, 1))
        print("patched %s" % QUERIES)

    # ---- sites-available/default ----
    with open(SITE, "r", encoding="utf-8") as fh:
        s = fh.read()

    # drop any earlier version of the block first (keeps this idempotent
    # across wording changes)
    s_clean = BLOCK_RE.sub("\n", s)

    if ANCHOR not in s_clean:
        print("!! default site: authorize anchor not found")
        return 1
    if s_clean.count(ANCHOR) != 1:
        print("!! default site: anchor not unique (%d)" % s_clean.count(ANCHOR))
        return 1

    out = s_clean.replace(ANCHOR, ANCHOR + S_BLOCK, 1)

    if out == s:
        print("default site already patched")
    else:
        backup(SITE)
        with open(SITE, "w", encoding="utf-8") as fh:
            fh.write(out)
        print("patched %s" % SITE)

    return 0


if __name__ == "__main__":
    if os.geteuid() != 0:
        print("must run as root")
        sys.exit(1)
    sys.exit(revert() if "--revert" in sys.argv else apply())
