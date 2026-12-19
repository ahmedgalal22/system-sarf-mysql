-- ═══════════════════════════════════════════════════════════════
-- Karta ERP — Complete Broker Removal Schema Migration (existing databases)
-- Run ONCE manually in a maintenance window AFTER updated application code is deployed.
-- Do NOT run from application startup, setup.php, or any PHP endpoint.
-- Pre-condition: mandatory pre-migration backup (mysqldump + JSON backup) completed,
--                and Step 0 confirms zero unexpected values in vehicle_owners.owner_type.
-- MySQL DDL causes implicit COMMIT — this script is NOT transactional.
-- Backup compatibility (Option A): pre-migration JSON backups contain vehicle_owners.owner_type
--                and CANNOT be restored directly into a post-migration schema.
--                Restore old JSON backups only against the pre-migration schema.
--                Immediately after this migration completes, create a fresh JSON backup.
-- Rollback = restore pre-migration backup into the pre-migration schema. No UNDO for DROP.
-- ═══════════════════════════════════════════════════════════════

USE karta_erp_v2;

-- Step 0 (manual, read-only — run first, abort if unexpected rows > 0 or schema mismatch):
-- SHOW COLUMNS FROM vehicle_owners LIKE 'owner_type';
-- SHOW INDEX FROM vehicle_owners WHERE Key_name = 'idx_owner_type';
-- SELECT owner_type, COUNT(*) AS row_count FROM vehicle_owners GROUP BY owner_type;
-- SELECT COUNT(*) AS unexpected_count FROM vehicle_owners WHERE owner_type IS NULL OR owner_type <> 'owner';

-- Step 1: Manual schema migration (execute ONLY after backup, code deploy, and Step 0 verification)
ALTER TABLE vehicle_owners
  DROP INDEX idx_owner_type,
  DROP COLUMN owner_type;

-- Step 2 (manual, read-only post-verification — expect empty results for both checks):
-- SHOW COLUMNS FROM vehicle_owners LIKE 'owner_type';
-- SHOW INDEX FROM vehicle_owners WHERE Key_name = 'idx_owner_type';
