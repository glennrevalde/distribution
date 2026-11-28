-- =====================================================================
--  G-SMaRT Distribution System - migration: Check as a payment option
--  of the POS Register and the FB POS (v10)
--
--  What it changes
--    1. The payment type of the kind Check (Check) is offered on the
--       POS Register and the FB POS, under the other payment options.
--       Paying a sale by check asks for the check's date, number and bank,
--       as on "Customer paying an account balance". Only a check dated
--       today or earlier is taken for a sale; a post-dated check pays an
--       account balance instead.
--       It is done once: a Check taken off the POS later on Point of Sale >
--       Payment Types & G.L. Accounts stays off when this file is run again.
--    2. A line in the audit trail.
--
--  No table or column is added, nothing is deleted and no amount or
--  quantity changes. Run 2027_05_03_payment_types_checks.sql first.
--
--  For an EXISTING G-SMaRT Distribution System database. New installs do not
--  need it: the bundled .sql files and tools/install.php include it.
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    Super Admin > Database updates (runs it on every company), or
--    phpMyAdmin: click the gsmart_distribution database > Import > this file > Go
--    or:         mysql -u root -p gsmart_distribution < 2027_05_17_pos_check_tender.sql
--  Run it on each company database (gsmart_distribution_company_002 ...) too,
--  unless Super Admin > Database updates does it for you.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
--  1. Check on the POS (once: the setting below marks it done)
-- ---------------------------------------------------------------------

UPDATE payment_methods SET show_in_pos = 1
 WHERE method_type = 'check' AND is_active = 1
   AND NOT EXISTS (SELECT 1 FROM settings WHERE setting_key = 'pos_check_tender');

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('pos_check_tender', '1');

-- ---------------------------------------------------------------------
--  2. Record the change in the audit trail
-- ---------------------------------------------------------------------

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
VALUES ('system', 'Database migration', '127.0.0.1', 'SQL migration', 'pos', 'pos.payment_types', 'settings_change', 'payment_method',
        'Check on the POS',
        'Migration 2027_05_17: Check is a payment option of the POS Register and the FB POS (checks dated today or earlier, with their date, number and bank)');

-- Done. Check is on the POS Register under the other payment options.
