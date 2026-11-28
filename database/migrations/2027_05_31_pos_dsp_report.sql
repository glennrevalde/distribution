-- =====================================================================
--  G-SMaRT Distribution System - migration: POS Sales - Detailed DSP
--  Report (v11)
--
--  What it changes
--    1. The report page Point of Sale > Reports > POS Sales - Detailed DSP
--       Report: every item sold at the counter, one line per item, with
--       its date, item code and description, payment mode (Credit for a
--       sale charged to the customer's account), memo, DR / invoice no.,
--       customer, price, average cost, quantity and unit of measure, the
--       total price, total cost and margin of the line, and the cashier.
--       Filtered by site, terminal, cashier, item and customer.
--    2. Who may open it: every role that may open POS Sales by Transaction
--       No. (detail) or POS Sales by Item, with the same print right.
--    3. A line in the audit trail.
--
--  No table or column is added, nothing is deleted and no amount or
--  quantity changes. Run 2027_05_17_pos_check_tender.sql first.
--
--  For an EXISTING G-SMaRT Distribution System database. New installs do not
--  need it: the bundled .sql files and tools/install.php include it.
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    Super Admin > Database updates (runs it on every company), or
--    phpMyAdmin: click the gsmart_distribution database > Import > this file > Go
--    or:         mysql -u root -p gsmart_distribution < 2027_05_31_pos_dsp_report.sql
--  Run it on each company database (gsmart_distribution_company_002 ...) too,
--  unless Super Admin > Database updates does it for you.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
--  1. The report page, under POS Sales by Transaction No. (detail)
-- ---------------------------------------------------------------------

SET @pos_mod  = (SELECT module_id FROM pages WHERE page_key = 'rpt.pos_sales_txn' LIMIT 1);
SET @pos_mod  = COALESCE(@pos_mod, (SELECT id FROM modules WHERE code = 'pos' LIMIT 1));
SET @txn_sort = (SELECT sort_order FROM pages WHERE page_key = 'rpt.pos_sales_txn' LIMIT 1);

INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu) VALUES
  ('rpt.pos_sales_dsp', @pos_mod, 'POS Sales - Detailed DSP Report', 'report', 'Reports', COALESCE(@txn_sort, 1900) + 5, 1);

-- ---------------------------------------------------------------------
--  2. Who may open it: the roles that read the POS sales reports
-- ---------------------------------------------------------------------

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, MAX(src.can_print), 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key IN ('rpt.pos_sales_txn', 'rpt.pos_sales_item')
  JOIN pages dst ON dst.page_key = 'rpt.pos_sales_dsp'
 WHERE src.allowed = 1
 GROUP BY src.role_id, dst.id;

-- ---------------------------------------------------------------------
--  3. Record the change in the audit trail
-- ---------------------------------------------------------------------

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
VALUES ('system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
        'POS Sales - Detailed DSP Report',
        'Migration 2027_05_31: Point of Sale > Reports > POS Sales - Detailed DSP Report (one line per item sold at the counter)');

-- Done. The report is on Point of Sale > Reports, under POS Sales by Transaction No. (detail).
