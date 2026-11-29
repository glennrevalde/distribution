-- =====================================================================
--  G-SMaRT Distribution System - migration: DSP / cashier dispatch
--  requests, their allocation to the warehouses, the Unserved Dispatch
--  Requests report and the DSP Sales & Collection Report (v12)
--
--  What it changes
--    1. Four new tables (nothing existing is changed or deleted):
--         dispatch_requests       one request per DSP site and date
--         dispatch_request_lines  each item asked for, in any unit of its
--                                 U/M set (kg, pack, box of 20, crate ...)
--         dispatch_allocations    how much of each line comes from each
--                                 warehouse (the dispatcher's allocation)
--         dispatch_request_txns   the Inventory Dispatches made for a
--                                 request (what was actually dispatched)
--    2. The numbers of the requests: DRQ-00001, DRQ-00002 ...
--    3. The pages:
--         Inventory > Dispatch Requests (the DSP / cashier's request)
--         Inventory > Dispatch Allocation (the dispatcher's dispatch form)
--         Inventory > Reports > Unserved Dispatch Requests
--         Point of Sale > Reports > DSP Sales & Collection Report
--    4. Who may open them:
--         Dispatch Requests: the roles of Dispatch Inventory (same rights)
--           and the roles of the POS Register (cashiers and supervisors)
--         Dispatch Allocation: the roles of Dispatch Inventory
--         Unserved Dispatch Requests: the roles of Transfers by Site and of
--           the POS Sales - Detailed DSP Report
--         DSP Sales & Collection Report: the roles of the POS Sales -
--           Detailed DSP Report and of the POS Register (to print their own)
--    5. A line in the audit trail.
--
--  Run 2027_05_31_pos_dsp_report.sql (v11) first.
--
--  For an EXISTING G-SMaRT Distribution System database. New installs do not
--  need it: the bundled .sql files and tools/install.php include it.
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    Super Admin > Database updates (runs it on every company), or
--    phpMyAdmin: click the gsmart_distribution database > Import > this file > Go
--    or:         mysql -u root -p gsmart_distribution < 2027_06_14_dispatch_requests.sql
--  Run it on each company database (gsmart_distribution_company_002 ...) too,
--  unless Super Admin > Database updates does it for you.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
--  1. The tables
-- ---------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS dispatch_requests (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_no    VARCHAR(20)  NOT NULL,
  request_date  DATE         NOT NULL,
  site_id       INT UNSIGNED NOT NULL,
  sales_rep_id  INT UNSIGNED NULL,
  status        VARCHAR(12)  NOT NULL DEFAULT 'submitted',
  memo          VARCHAR(255) NULL,
  requested_by  INT UNSIGNED NULL,
  submitted_at  DATETIME     NOT NULL,
  updated_by    INT UNSIGNED NULL,
  updated_at    DATETIME     NULL,
  allocated_by  INT UNSIGNED NULL,
  allocated_at  DATETIME     NULL,
  cancelled_by  INT UNSIGNED NULL,
  cancelled_at  DATETIME     NULL,
  UNIQUE KEY uq_dreq_no (request_no),
  UNIQUE KEY uq_dreq_site_date (request_date, site_id),
  KEY ix_dreq_rep (sales_rep_id),
  KEY ix_dreq_status (status, request_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dispatch_request_lines (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_id   INT UNSIGNED NOT NULL,
  item_id      INT UNSIGNED NOT NULL,
  uom_id       INT UNSIGNED NOT NULL DEFAULT 0,
  unit_code    VARCHAR(20)  NOT NULL DEFAULT '',
  factor       DECIMAL(15,6) NOT NULL DEFAULT 1,
  is_crate     TINYINT(1)   NOT NULL DEFAULT 0,
  qty          DECIMAL(15,4) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_drl (request_id, item_id, uom_id),
  KEY ix_drl_item (item_id),
  CONSTRAINT fk_drl_request FOREIGN KEY (request_id) REFERENCES dispatch_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dispatch_allocations (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_id   INT UNSIGNED NOT NULL,
  item_id      INT UNSIGNED NOT NULL,
  uom_id       INT UNSIGNED NOT NULL DEFAULT 0,
  from_site_id INT UNSIGNED NOT NULL,
  qty          DECIMAL(15,4) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_dal (request_id, item_id, uom_id, from_site_id),
  KEY ix_dal_site (from_site_id, item_id),
  CONSTRAINT fk_dal_request FOREIGN KEY (request_id) REFERENCES dispatch_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dispatch_request_txns (
  request_id   INT UNSIGNED NOT NULL,
  txn_id       BIGINT UNSIGNED NOT NULL,
  linked_at    DATETIME     NULL,
  PRIMARY KEY (request_id, txn_id),
  KEY ix_drt_txn (txn_id),
  CONSTRAINT fk_drt_request FOREIGN KEY (request_id) REFERENCES dispatch_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  2. The request numbers
-- ---------------------------------------------------------------------

INSERT IGNORE INTO sequences (seq_key, prefix, next_no, pad) VALUES ('dispatch_request', 'DRQ-', 1, 5);

-- ---------------------------------------------------------------------
--  3. The pages
-- ---------------------------------------------------------------------

SET @inv_mod   = (SELECT module_id FROM pages WHERE page_key = 'inv.dispatch' LIMIT 1);
SET @inv_mod   = COALESCE(@inv_mod, (SELECT id FROM modules WHERE code = 'inv' LIMIT 1));
SET @pos_mod   = (SELECT module_id FROM pages WHERE page_key = 'rpt.pos_sales_dsp' LIMIT 1);
SET @pos_mod   = COALESCE(@pos_mod, (SELECT id FROM modules WHERE code = 'pos' LIMIT 1));
SET @disp_sort = COALESCE((SELECT sort_order FROM pages WHERE page_key = 'inv.dispatch' LIMIT 1), 1000);
SET @trf_sort  = COALESCE((SELECT sort_order FROM pages WHERE page_key = 'rpt.transfer_site' LIMIT 1), 1500);
SET @dsp_sort  = COALESCE((SELECT sort_order FROM pages WHERE page_key = 'rpt.pos_sales_dsp' LIMIT 1), 1905);

INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu) VALUES
  ('inv.dispatch_requests',  @inv_mod, 'Dispatch Requests',             'transaction', 'Transactions',     @disp_sort - 4, 1),
  ('inv.dispatch_alloc',     @inv_mod, 'Dispatch Allocation',           'transaction', 'Transactions',     @disp_sort - 2, 1),
  ('rpt.dispatch_unserved',  @inv_mod, 'Unserved Dispatch Requests',    'report',      'Transfer Reports', @trf_sort + 5,  1),
  ('rpt.dsp_sales_collection', @pos_mod, 'DSP Sales & Collection Report', 'report',    'Reports',          @dsp_sort + 3,  1);

-- ---------------------------------------------------------------------
--  4. Who may open them
-- ---------------------------------------------------------------------

-- Dispatch Requests: the roles of Dispatch Inventory with their rights, and the roles of the POS Register
INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT x.role_id, dst.id, 1, MAX(x.c), MAX(x.e), 0, MAX(x.p), 0
  FROM (SELECT src.role_id, src.can_create AS c, src.can_edit AS e, src.can_print AS p
          FROM role_page_access src JOIN pages sp ON sp.id = src.page_id AND sp.page_key = 'inv.dispatch' WHERE src.allowed = 1
        UNION ALL
        SELECT src.role_id, 1, 1, 1
          FROM role_page_access src JOIN pages sp ON sp.id = src.page_id AND sp.page_key = 'pos.register' WHERE src.allowed = 1 AND src.can_create = 1) x
  JOIN pages dst ON dst.page_key = 'inv.dispatch_requests'
 GROUP BY x.role_id, dst.id;

-- Dispatch Allocation: the roles of Dispatch Inventory, with the same rights
INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, MAX(src.can_create), MAX(src.can_edit), 0, MAX(src.can_print), 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'inv.dispatch'
  JOIN pages dst ON dst.page_key = 'inv.dispatch_alloc'
 WHERE src.allowed = 1
 GROUP BY src.role_id, dst.id;

-- Unserved Dispatch Requests: the roles of Transfers by Site and of the POS Sales - Detailed DSP Report
INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, MAX(src.can_print), 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key IN ('rpt.transfer_site', 'rpt.pos_sales_dsp')
  JOIN pages dst ON dst.page_key = 'rpt.dispatch_unserved'
 WHERE src.allowed = 1
 GROUP BY src.role_id, dst.id;

-- DSP Sales & Collection Report: the roles of the POS Sales - Detailed DSP Report, and cashiers (their own report)
INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT x.role_id, dst.id, 1, 0, 0, 0, MAX(x.p), 0
  FROM (SELECT src.role_id, src.can_print AS p
          FROM role_page_access src JOIN pages sp ON sp.id = src.page_id AND sp.page_key = 'rpt.pos_sales_dsp' WHERE src.allowed = 1
        UNION ALL
        SELECT src.role_id, 1
          FROM role_page_access src JOIN pages sp ON sp.id = src.page_id AND sp.page_key = 'pos.register' WHERE src.allowed = 1 AND src.can_create = 1) x
  JOIN pages dst ON dst.page_key = 'rpt.dsp_sales_collection'
 GROUP BY x.role_id, dst.id;

-- ---------------------------------------------------------------------
--  5. Record the change in the audit trail
-- ---------------------------------------------------------------------

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
VALUES ('system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
        'Dispatch Requests, Dispatch Allocation, Unserved Dispatch Requests, DSP Sales & Collection Report',
        'Migration 2027_06_14: DSP / cashier dispatch requests, their allocation to the warehouses, and two reports');

-- Done. Inventory > Dispatch Requests and Dispatch Allocation, Inventory > Reports > Unserved Dispatch Requests,
-- Point of Sale > Reports > DSP Sales & Collection Report.
