-- =====================================================================
--  G-SMaRT Distribution System - migration: a crate that holds kilos of
--  two (or more) production / expiry dates of the same item (v16)
--
--  What it changes
--    1. One new table (nothing existing is changed or deleted):
--         crate_parts   the date groups of a crate filled from more than
--                       one group of loose stock (Kilos to Crates on
--                       Dispatch Inventory, Convert Kilos to Crates): the
--                       kilos of each production / expiry date in it, in
--                       the order they are taken out (earliest expiry
--                       first). A crate with one date has no row here: its
--                       dates stay on the crate itself, as before.
--    2. A line in the audit trail.
--
--  Run 2027_06_28_kilos_and_sacks.sql (v14) first.
--
--  For an EXISTING G-SMaRT Distribution System database. New installs do not
--  need it: the bundled .sql files and tools/install.php include it.
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    Super Admin > Database updates (runs it on every company), or
--    phpMyAdmin: click the gsmart_distribution database > Import > this file > Go
--    or:         mysql -u root -p gsmart_distribution < 2027_07_12_crate_parts.sql
--  Run it on each company database (gsmart_distribution_company_002 ...) too,
--  unless Super Admin > Database updates does it for you.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
--  1. The table
-- ---------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS crate_parts (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  crate_id        BIGINT UNSIGNED NOT NULL,
  seq             SMALLINT UNSIGNED NOT NULL DEFAULT 1,   -- the order the kilos come out: the earliest expiry first
  production_date DATE NULL,
  expiry_date     DATE NULL,
  qty             DECIMAL(15,4) NOT NULL DEFAULT 0,       -- base units (kilos or packs) of this date put in the crate
  from_lot        VARCHAR(25)  NULL,                      -- the group of loose stock they came from ("prod|exp"; "|" no dates)
  KEY ix_crate_parts (crate_id, seq),
  CONSTRAINT fk_cp_crate FOREIGN KEY (crate_id) REFERENCES crates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  2. The audit trail (written once)
-- ---------------------------------------------------------------------

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'inv', 'inv.crates', 'create', 'crate_parts',
       'Crates with two dates',
       'Migration 2027_07_12: a crate may hold kilos of two or more production / expiry dates of the same item (table crate_parts)'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM audit_trail WHERE record_type = 'crate_parts' AND reason LIKE 'Migration 2027_07_12:%');

-- Done. On Dispatch Inventory (Kilos to Crates) and Convert Kilos to Crates, tick two groups of loose stock to fill
-- crates from both: the crate in which the older group runs out holds the rest from the next one, and keeps both dates.
