-- ============================================================
-- HMS import — put the MAC where the application actually reads it
-- Run: mysql -u radius -p radius < /var/www/html/isp-system/deploy/hms_fix_mac_address.sql
--
-- Background
-- ----------
-- The HMS migration wrote the customer MAC into `customers.mac`. That column
-- is dead: no page, cron or auth path reads it. The field the application
-- actually uses is `customers.mac_address`:
--
--   includes/mac_lock.php      writes / reads it to lock a user to one device
--   mac_lock.php               "MAC locked to X" on the profile
--   clear_mac.php              the "Unlock MAC" action
--   radius_post_auth.php       only saves a MAC when this column is empty
--
-- So imported MACs were invisible in the UI. This copies them across.
--
-- Side effect to be aware of
-- --------------------------
-- Once `mac_address` is populated, mac_lock.php will enforce it by writing
-- `radcheck.Calling-Station-Id`. A customer whose router changed MAC since the
-- HMS export (2026-10-01) would then fail authentication. If that happens,
-- clear the lock for that one customer from the profile ("Unlock MAC"), or:
--
--   UPDATE customers SET mac_address = NULL WHERE username = 'the_username';
--   DELETE FROM radcheck WHERE username = 'the_username'
--     AND attribute = 'Calling-Station-Id';
--
-- To disable MAC locking globally instead:
--
--   UPDATE system_config SET config_value = '0' WHERE config_key = 'auto_mac_lock';
-- ============================================================
USE radius;

-- Before
SELECT COUNT(*)                                    AS customers_total,
       SUM(mac IS NOT NULL AND TRIM(mac) <> '')    AS mac_filled,
       SUM(mac_address IS NOT NULL AND TRIM(mac_address) <> '') AS mac_address_filled
FROM customers;

-- Copy, upper-cased (the lock comparison in mac_lock.php is case-sensitive
-- against FreeRADIUS' upper-case Calling-Station-Id), and only where empty so
-- re-running is harmless and hand-edited values are never overwritten.
UPDATE customers
   SET mac_address = UPPER(TRIM(mac))
 WHERE mac IS NOT NULL
   AND TRIM(mac) <> ''
   AND (mac_address IS NULL OR TRIM(mac_address) = '');

SELECT ROW_COUNT() AS rows_updated;

-- After
SELECT COUNT(*)                                    AS customers_total,
       SUM(mac IS NOT NULL AND TRIM(mac) <> '')    AS mac_filled,
       SUM(mac_address IS NOT NULL AND TRIM(mac_address) <> '') AS mac_address_filled
FROM customers;

-- Sanity: show a few, and confirm none are malformed
SELECT username, mac, mac_address
FROM customers
WHERE mac_address IS NOT NULL
ORDER BY id
LIMIT 5;

SELECT COUNT(*) AS malformed_mac_address
FROM customers
WHERE mac_address IS NOT NULL
  AND mac_address NOT REGEXP '^([0-9A-F]{2}:){5}[0-9A-F]{2}$';

