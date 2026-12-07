-- Run on the REHEARSAL database after `php artisan migrate`. Read-only.
SELECT COUNT(*) AS lines_, COUNT(DISTINCT inv_seq) AS distinct_seq, SUM(inv_seq IS NULL) AS null_seq,
       SUM(inv_deleted_at IS NOT NULL) AS tombstones, MAX(inv_seq) AS max_seq, MIN(inv_rev) AS min_rev
  FROM invontaie;                                              -- lines_ = distinct_seq, null_seq = 0, tombstones = 0
SELECT value AS counter FROM sync_sequences WHERE name = 'invontaie';   -- = max_seq
SELECT COUNT(*) AS lines_whose_seq_differs_from_inv_no FROM invontaie WHERE inv_seq <> inv_no;  -- 0 right after the migration
SELECT COUNT(*) AS duplicate_identity_groups FROM (
  SELECT 1 FROM invontaie GROUP BY inv_usr_no, inv_lemp_no, inv_pntg_no, inv_prd_no HAVING COUNT(*) > 1) d;  -- informational
SELECT COUNT(*) AS qr_without_product FROM gestqr g LEFT JOIN products p ON p.prd_no = g.gqr_prd_no WHERE p.prd_no IS NULL;  -- 0
SELECT COUNT(*) AS lines_without_user FROM invontaie i LEFT JOIN users u ON u.usr_no = i.inv_usr_no WHERE u.usr_no IS NULL;  -- informational (no FK)
SELECT usr_role, COUNT(*) FROM users GROUP BY usr_role;      -- everyone 'employee' until inventory:set-role
