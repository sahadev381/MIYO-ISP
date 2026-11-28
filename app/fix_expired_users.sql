USE radius;
-- Remove all Auth-Type=Reject — these block auth completely
-- Expired PPPoE users should hit EXPIRED pool, not be rejected
DELETE FROM radcheck WHERE attribute = 'Auth-Type';

-- Confirm blocked users have correct status
UPDATE customers SET status='blocked' WHERE blocked=1 AND status='active';

SELECT CONCAT('Removed Auth-Type entries: done. Blocked users: ',
    (SELECT COUNT(*) FROM customers WHERE blocked=1)) AS status;
