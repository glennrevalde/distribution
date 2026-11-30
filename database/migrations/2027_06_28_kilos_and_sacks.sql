-- =====================================================================
--  G-SMaRT Distribution System - migration: the U/M set "Kilos and
--  sacks" (v14)
--
--  What it changes
--    1. A ready-made U/M set, Kilos and sacks (Weight, base unit kg):
--         kg   Kilogram                the base unit; sales start in kg
--         SCK  Sack (weight varies)    the kilos differ from sack to sack;
--                                      purchases start in SCK
--       An item kept in this set is received, transferred, dispatched and
--       sold by the sack or by the kilo, every sack with its own number,
--       weight and dates, followed in the Crate Center: the same as an
--       item in Kilos and crates.
--       Nothing is added when the company already has a set of that name.
--    2. A marker setting (uom_kilos_sacks), so the program knows the
--       update is in.
--    3. A line in the audit trail.
--
--  Written for MySQL 5.5 and later (and MariaDB). Safe to run twice.
--  Run it on each company database (the platform's Database updates page
--  does it for every company).
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
--  1. The set and its two units
-- ---------------------------------------------------------------------

INSERT INTO uom_sets (name, uom_kind, base_unit, is_active)
SELECT 'Kilos and sacks', 'weight', 'kg', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM uom_sets WHERE name = 'Kilos and sacks')
   AND NOT EXISTS (SELECT 1 FROM settings WHERE setting_key = 'uom_kilos_sacks');

-- only into a set that has no units yet (the one just added)
INSERT INTO uom_units (set_id, code, name, factor, is_base, is_sales_default, is_purchase_default, sort_order, is_variable)
SELECT s.id, x.code, x.uname, x.factor, x.is_base, x.sales_default, x.purchase_default, x.sort_order, x.is_variable
  FROM uom_sets s
  JOIN (SELECT 'kg' AS code, 'Kilogram' AS uname, 1 AS factor, 1 AS is_base, 1 AS sales_default, 0 AS purchase_default, 0 AS sort_order, 0 AS is_variable
        UNION ALL
        SELECT 'SCK', 'Sack (weight varies)', 1, 0, 0, 1, 1, 1) x
 WHERE s.name = 'Kilos and sacks'
   AND NOT EXISTS (SELECT 1 FROM uom_units u WHERE u.set_id = s.id);

-- ---------------------------------------------------------------------
--  2. The marker
-- ---------------------------------------------------------------------

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('uom_kilos_sacks', '1');

-- ---------------------------------------------------------------------
--  3. Record the change in the audit trail
-- ---------------------------------------------------------------------

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'inv', 'inv.uom', 'create', 'uom_set',
       'Kilos and sacks',
       'Migration 2027_06_28: the ready-made U/M set Kilos and sacks (kg, and SCK: a sack whose kilos vary, followed like a crate)'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM audit_trail WHERE record_type = 'uom_set' AND reason LIKE 'Migration 2027_06_28:%');

-- Done. Inventory > Lists > U/M Set List shows Kilos and sacks; choose it on an item to keep the item in sacks.
