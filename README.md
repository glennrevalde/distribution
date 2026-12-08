# G-SMaRT Distribution System

A web system for distributors of chilled and frozen goods, built on G-SMaRT Accounting. It adds supplier allocations, pick-ups at the supplier, stock received and sold in **crates and sacks whose weight varies**, and crate-by-crate (sack-by-sack) tracking of production and expiry dates, on top of the full accounting system: Financial, Fixed Assets, Customers (A/R), Vendors (A/P), Inventory, Point of Sale, Banking, BIR Reports, the Community and System Administration.

It runs several companies from one installation, each with its own database, managed by a Super Admin.

Plain HTML, CSS, JavaScript, PHP and MySQL. No framework, no build step, no CDN: Bootstrap, Bootstrap Icons and the fonts are inside `assets/`, so it runs offline on XAMPP, WAMP, Laragon or any PHP host.

---

## 1. Requirements

| | |
|---|---|
| PHP | 8.1 or newer (8.2+ recommended), with `pdo_mysql` and `mbstring` (on by default in XAMPP) |
| Database | MySQL 5.5.3 or newer (5.5, 5.6, 5.7, 8.x) or MariaDB 5.5 or newer |
| Web server | Apache (the `.htaccess` files are included) or nginx (section 10) |
| Browser | Any current browser, desktop or phone |

**PHP and MySQL versions are separate.** The database can be as old as MySQL 5.5, but the PHP code needs PHP 8.1 or newer. If your MySQL 5.5 came with an old XAMPP (PHP 5), install a current XAMPP or point a PHP 8 install at your MySQL 5.5 server in `config/config.php`.

## 2. Install with XAMPP and phpMyAdmin

1. Unzip so you have `C:\xampp\htdocs\gsmart-distribution\index.php`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open <http://localhost/phpmyadmin>, choose **Import**, pick **one** of these files and press **Go**:
   - `database/gsmart_distribution_clean.sql`: the clean database. Chart of accounts, tax codes, terms, U/M sets (kilos and crates, kilos and sacks, packs and crates), roles with their page access, the user accounts, sites, POS terminals and number series. **No customers, suppliers, items or transactions.** Use this one to start real work.
   - `database/gsmart_distribution_sample.sql`: the same set-up plus the demo company, **Northpoint Cold Chain Distributors Inc.**, with about two and a half months of sample data in every module: suppliers and their items, allocations and pick-ups (received, being picked up today, waiting for tomorrow), crates received, sold whole and by the kilo, moved, converted and condemned, crates sent to the van stores and their closings with shrinkage and shortages, shortage charges and their collection, invoices, sales receipts, POS shifts, bills, payments, banking, fixed assets and more.

   Each file creates **two databases**: `gsmart_distribution` (Company 1) and `gsmart_distribution_master` (the platform: the Super Admin and the list of companies). Importing drops and recreates their tables.
4. If your MySQL `root` user has a password, put it in `config/config.php` (`'pass'`), or set the `DB_PASS` environment variable.
5. Open <http://localhost/gsmart-distribution/> and log in (section 4).

Keep these two database names when importing: the platform database records Company 1 under `gsmart_distribution`. To use other names, set the company database name in `config/config.php` (the platform database is the same name followed by `_master`) and install from the command line (section 3), which builds both databases under the new names.

The sample data is dated relative to the day the file was made (November 2026). To rebuild it dated around today, use the command line below.

## 3. Install from the command line (alternative)

```bash
php tools/install.php --drop            # empty company database with the set-up (DELETES ALL DATA)
php tools/install.php --drop --demo     # the same, plus the sample transactions dated around today
php tools/build_platform.php superadmin 'SuperAdmin@2026'   # the platform database, Company 1 and the Super Admin
php tools/build_release.php             # rebuilds both .sql files in database/ from scratch
```

`build_platform.php` is for a server with no platform database yet; `build_release.php` drops and rebuilds both databases itself.

Settings come from `config/config.php`; `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS` override them.

## 4. User accounts, lowest to highest

The same accounts are in both .sql files.

| # | Username | Password | Role | What they can do |
|---|---|---|---|---|
| 1 | `glenn` | `Demo@12345` | Pick-Up Crew | Only the pick-ups assigned to him: weigh and date the crates at the supplier and mark the pick-up complete. Can view the Crate Center. |
| 2 | `cashier1` | `Demo@12345` | Cashier | POS Register at Naga Outlet Counter 1 only: sales (crates included), returns, cash drops, own shift |
| 3 | `supervisor` | `Demo@12345` | POS Supervisor | Cashier rights plus approving voids, refunds, discounts and price overrides, approval codes, X/Z readings |
| 4 | `salesrep` | `Demo@12345` | Sales Representative | Estimates, sales orders and invoices (by the crate or by the kilo), sales reports, viewing the Crate Center and crate reports |
| 5 | `allocator` | `Demo@12345` | Allocation Officer | Supplier Items, Supplier Allocation and Pick-Up Supplier Items for every crew member; views the Crate Center and the receipts; allocation and crate reports |
| 6 | `invclerk` | `Demo@12345` | Inventory Clerk | Items, U/M sets, sites, receiving, pick-ups, adjustments, transfers (by the crate too), Inventory Transfer Closing, Shortage Charges, builds, processing, counts, Crate Center, Convert Crates to Kilos, Move Crates, inventory, crate, shortage and shrinkage reports |
| 7 | `arclerk` | `Demo@12345` | A/R Clerk | Every customer transaction (invoices and sales receipts in crates included), payments (collecting shortages too), Shortage Charges, statements, receivables and shortage reports |
| 8 | `apclerk` | `Demo@12345` | A/P Clerk | Allocations, pick-ups and supplier items, purchase orders, receiving, bills, Pay Bills with withholding, advances, debit memos, payables and withholding reports |
| 9 | `accountant` | `Demo@12345` | Accountant | Financial, Fixed Assets, Banking, BIR Reports, inventory adjustments and Inventory Transfer Closing; views the customer, vendor and inventory pages; every report |
| 10 | `auditor` | `Demo@12345` | Auditor | View-only access to every page, report and the audit trail; cannot change anything |
| 11 | `admin` | `Admin@12345` | Administrator and **Company Owner** | Everything in the company: users, roles, page access, settings, the Company Code and join requests. Must choose a new password at the first log-in. |
| 12 | `superadmin` | `SuperAdmin@2026` | **Super Admin** (platform) | Belongs to no company. Manages the platform: adds companies, assigns owners, opens any company, runs database updates. |

Everyone logs in on the same page (`login.php`); the page finds the user's company by the username, and the Super Admin lands on the platform pages.

**Change the passwords of `admin` and `superadmin`, and deactivate the demo accounts you don't need, before real use** (System Administration → User Accounts).

## 5. Several companies

The system serves any number of companies. Each has its **own database**, so no company can see, change or report on another's records.

- **Adding a company:** log in as `superadmin`, open **Companies → New company**, enter the company's details, choose the company whose set-up is copied (Company 1 by default), choose whether employees need approval, and the owner's account. **Create company** makes the database `gsmart_distribution_company_002` (then `_003` …), creates every table, copies the set-up lists only (settings, roles and page access, chart of accounts, terms, tax codes, U/M sets including the crate units, categories and so on), creates the owner (who changes the temporary password at the first log-in), checks the new database and switches the company on. No customers, suppliers, items, transactions or users are copied.
- **Company Owner:** each company has one. The owner manages the company's users, approves employees who join with the **Company Code** (log-in page → *Join your company*), and can regenerate the code. `admin` is the owner of Company 1.
- **Super Admin pages:** Companies (with Open, to work inside any company), New company, Database updates, Super Admins, Platform settings, Platform audit log.
- **One user, two companies:** an administrator can give a user of another company access with **User Accounts → Add user from another company**; the company name in the top bar then switches between them.
- **MySQL rights:** the MySQL user in `config/config.php` creates the company databases, so it needs CREATE and DROP on databases and full rights inside them, including TRIGGER (XAMPP's `root` has all of them). On MySQL 5.5 with binary logging on, creating triggers also needs SUPER or `log_bin_trust_function_creators = 1`.
- **Command line:** `php tools/platform.php list | reset-superadmin <username> <password> | sync <company id> | update-all`.

## 6. The distribution features

### Supplier allocation and pick-up (Vendors → Distribution)

- **Supplier Items:** per supplier, the items it sells you, the unit it allocates them in (crates, kilos or packs), its own item code and the last cost. Fills the allocation form and prices the pick-up receipt.
- **Supplier Allocation:** Supplier, Date and Location, then **Go** lists the supplier's items. Type the quantity of each, untick **Use** to leave a line out, copy or delete lines, assign it to a pick-up crew member (or type a name). Buttons: New allocation, Reset, Save, Save & New, Close, Cancel allocation. Status: Allocated, Being picked up, Received, Cancelled.
- **Pick-Up Supplier Items:** built for the crew's phone. One day at a time (with arrows), **Only the pick-ups assigned to me**, one card per supplier with its progress. **Weigh crates** opens the crate window: one row per crate with Seq, Crate no., Heads, Weight, Production date and Expiry date. Heads and dates typed on the first crate are copied to the crates below at once, and every crate whose weight is typed passes its heads and dates to the next one; the weight is never copied and every copied value can be changed. **Replicate** copies the first crate's heads and dates down again, Enter jumps to the next weight, and a scale readout shows the total. Items by the kilo or pack get a quantity box. **Reset** clears a card. **Pick-up complete** receives everything into the location on an **Item Receipt** at the supplier's last cost; the bill is entered later with Enter Bill for Received Items. Voiding that receipt reopens the pick-up (refused while any of its crates has been sold or moved).
- **Report:** Supplier Allocation vs Pick-Up.

### Crates

- **The crate unit:** in a U/M set (Inventory → Unit of Measure) tick **Varies (crate)** on a unit such as `CRT`. Its kilos per crate vary, so no factor is used. The base unit is kilos (poultry, meat) or packs (packed goods). Stock, cost and price stay per kilo (or pack); every crate is followed with its own number, weight, heads, production and expiry dates.
- **Receiving:** pick-ups, Receive Items, Receive Items and Enter Bills, Enter Bills and Write Checks. Choose the crate unit on a line and the crate window opens. Crate numbers are given in sequence and can never be duplicated among open crates.
- **Selling:** Create Invoices, Enter Sales Receipts and the POS Register. Choose the crate unit to sell **whole crates** (type Crates needed and press **Oldest first**, or tick them), or sell in kilos and press the crate button to take **kilos out of a crate**. A crate of 12.87 kg from which 6 kg is sold keeps 6.87 kg; when the rest is sold it leaves the crates on hand. Documents show and print the crates under each line, with their expiry dates.
- **Stock in crates is sold by the crate:** a line that names no crate may only take the loose stock (not in any open crate). Otherwise the sale is refused with the loose quantity, until the crate is chosen or crates are converted.
- **Convert Crates to Kilos** (Inventory → Crates): stops following the ticked crates; what is left in them is sold as loose kilos. Nothing is posted.
- **Convert Kilos to Crates** (Inventory → Crates): the other way round. The site's items kept in crates are listed with what is loose; **Kilos to Crates** (or **Packs to Crates**) opens the crate window: tick the production / expiry group, type each crate's figure as the scale reads it (`1330` = 13.30 kg), and the loose stock becomes new open crates numbered on from the last one, with the group's dates. Two groups ticked fill crates from both, the earliest expiry first; the crate in which the first runs out holds both dates (v16). Nothing is posted.
- **Move Crates to Another Site:** an inventory transfer that carries the crates, with their numbers and dates, to the other site.
- **Transfer Inventory by the crate:** a line of an item with open crates has a **Crates** button; the crates ticked go to the outlet or van store whole, with their numbers, heads, weights and dates. Kilos without a crate can only come from the loose stock of the site.
- **Dispatch Inventory** (Inventory → Transactions, number series `DSP-`): sends stock to a van or outlet like a transfer, with what the dispatch counter needs. Each line has a **Conversion**: *As kept* (crates on hand go whole, picked in the crate window) or *Kilos to Crates* (loose kilos or packs are put into new crates as they leave). The crate window has **Find figure**: type the figure the scale shows (`1294` for 12.94 kg) and the crates of similar weight are filtered; Enter takes the crate. A **Dispatch** column takes each crate's figure as read at the counter and checks it against the crate. When filling crates, the crate number follows on from the last one and can be typed over (the crates below carry on +1), the loose stock is shown by production / expiry group to choose from, and the crates take that group's dates. Saving moves the stock at average cost (nothing posted), fills the crates at the source and moves them; voiding takes it all back. **Print POS Receipt** prints it as *INVENTORY DISPATCH* with **Dispatched by:**.
- **Dispatch from many sites to one** (v8): **From sites** takes one site or several; each line names the site it leaves from, with the site's coloured marker, and takes its stock, date groups and crates from that site. **Stock at the sites** lists what the sites chosen hold, item by item with each site's marker, crates, loose stock and earliest expiry; filter it by item code or name, hide a site by pressing its name, and **Add** an item on a line from that site. The total says what each site gives.
- **Production and expiry dates of stock in crates** (v5): the stock in a crate carries the crate's own dates. Crates received go each into the date group of its own dates (several dates on one line are split by crate); stock sold, moved, adjusted, charged or filled from a crate leaves that crate's group; a line that names no crate takes loose stock (the kilos in open crates are left aside in each group). Kilos to Crates with dates typed for stock without dates moves the stock to those dates too. Rebuild Data and the re-costing after a back-dated document keep the dates every line had.
- **Production and Expiry Dates** (Inventory → Transactions): every item that keeps dates, site by site: on hand, with dates, without dates and in crates; the date groups and what their crates hold; and the documents that brought in stock without dates, with the reason (imported before the date columns existed, received in crates before v5, tracking off at the time, and so on). **Put in agreement with the crates** gives each date group what its crates hold; **Give dates** gives known dates to stock without them. Both are recorded as a date change: an inventory adjustment that moves the quantity between date groups at the same value (nothing posted to the ledger), voided to take it back.
- **Imports with dates** (v5): "Receive items and enter bills" has `production_date` and `expiry_date`, and "Inventory items" has `opening_production_date` and `opening_expiry_date`; with tracking on they are needed for items that keep dates. A column the import does not read is named in the result ("Not read").
- **Units and quantity tooltips** (Transfer Inventory and Dispatch Inventory): every quantity shows its unit after it (`197.26 kg`, `274 pack`). For an item with two units or more, holding the pointer over the quantity (or tapping it) shows what it is made of: in crates and loose, the crates chosen, or the quantity in its other units (`= 2.25 box (20 pack each)`).
- **Print POS Receipt** (on a saved transfer or dispatch, and on a closing for its transfer back): a slip for a 58 or 80 mm POS printer or a Bluetooth roll printer, or a PDF to send. One row per crate (**Crate# | Item Code | Qty/Unit**, e.g. `11.65kg`), the crate number in bold and larger, loose quantities in the unit entered, totals with the number of crates, and **Transferred by:** / **Received by:** signature lines. v8: **Group by Item code** puts a subtotal (crates and kilos) under each item code, and on a dispatch from many sites prints each row's site code; **Group by Site** gives a heading and a subtotal per site.
- **Adjust Quantity/Value on Hand crate by crate:** an item kept in crates has a **Crates** button on its line (and beside New qty in Per Batch). The window lists the open crates at the site and the loose stock; type the new weight (or the difference) of each crate that changed. The line's quantity is the total. A crate can go down to 0 (Used up) or back up to what it came in with; the system never spreads a lump adjustment over the crates by itself, and lowering crated stock without naming crates is limited to the loose stock. Set Qty to Zero, shortages charged to a person, edits and voids work crate by crate.
- **Crate Center:** the crates by item and site (count, kilos, average per crate, earliest expiry) and every crate with how full it is, filtered by site, item, status, expiry window and crate number; each crate has a sheet with its full history.
- **Agreement with the books:** a site's open crates never hold more than its stock on hand. Physical counts, builds and processing orders that take stock without naming crates take it from the oldest-expiring crates automatically (Adjust Quantity/Value on Hand names its crates). Edits, voids and deletes put the kilos back into their crates.
- **Reports** (Inventory → Reports → Crate Reports): Crates Remaining by Item (with the loose kilos if wanted), Kilos per Crate by Item, Crates Sold with Production and Expiry Dates, Crate Movement History, Crates Received by Supplier.
- **Dispatch Requests** (v12, Inventory → Transactions, number series `DRQ-`): the DSP / cashier dispatch request. Each outlet or van store asks the warehouses for its stock of a date, item by item in **every unit of the item's U/M set** (kilos, crates, packs, a box of 20 packs, a sack of 25 kg, pieces, dozens, bundles), against **Warehouse stocks availability** (one column per warehouse), **Total**, **Submitted request** (the other DSPs of the date), **Available balance** and **Place request**, with the **Totals** of Kilos and Crates (and the other units) at the foot. **Save & Submit Request**, then **Edit Submitted Request** until it is dispatched; Cancel with a reason.
- **Dispatch Allocation** (v12, the dispatch form): every DSP's request of a date side by side, what is left at each warehouse, and how much each warehouse gives each DSP in crates, kilos or the unit asked for (**Fill from requests** fills it as far as the stock goes). **Prepare dispatch** opens Dispatch Inventory filled in from the allocation: the warehouses, the To site, the oldest crates picked and the quantities; the dispatch list shows the allocated requests waiting.
- **Unserved Dispatch Requests** (v12, Inventory → Reports → Transfer Reports): what was requested less what was dispatched, line by line, with the estimated sales lost; filtered by dates, DSP / cashier and item; Export to spreadsheet or **Export to CSV**.
- **Transfer Reports** (v8, Inventory → Reports → Transfer Reports): **Transfers by Item Code** and **Transfers by Site** list what Transfer Inventory and Dispatch Inventory sent, grouped with a subtotal per item code or per site, with the production and expiry dates each line went with and the days it had left when sent.
- **Home:** open crates in storage with the number expiring within three days, and Today's pick-ups.

### Payment types, checks and the Check Registry (v9)

- **Payment Types & G.L. Accounts** (Point of Sale → Setup): every payment type (Cash, Check, BPI, Metrobank, EastWest, Gotymebank, BOC, GCash ...) with the General Ledger account it is debited to, at the POS and on every payment form.
- **Customer paying an account balance** at the POS: the customer's outstanding invoices to tick, then the payment details.
- **Check on the POS** (v10): a sale can be paid by check, dated today or earlier, from a customer on the list.
- **POS Sales - Detailed DSP Report** (v11, Point of Sale → Reports): every item sold at the counter, one line per item, with its payment mode (Credit for a charge sale), memo, DR / invoice number, customer, price, average cost, quantity, unit, total price, total cost, margin and cashier.
- **DSP Sales & Collection Report** (v12, Point of Sale → Reports): a DSP's day on the company's form: Cash/GCash/Bank Sales and Credit Sales by customer (quantity per unit of measure and amount), Collection (customer, payment type, amount), the Cash Summary by payment type, and the Prepared by / Cash received by signatures. Prints on one A4 page.
- **Checks**: date, number, bank and amount. Post-dated checks wait as Pending (Receipt of Post Dated Check on the cashier's reports) and become payments, with their journal entries, on their date. **Customer Checks** marks them Cleared or Returned; the **Check Registry** lists them.

### Van stores, outlets and shortages (Inventory)

- **Inventory Transfer Closing:** the van salesman remits his sales and brings back what is left. Choose the van store or outlet (From), the warehouse or cold storage (To) and the date; every item it still holds is listed with its balance, one line per crate and one for the loose stock. Type what came back in **Transfer Qty/Wgt** (re-weighed crates, kilos, packs or any unit of the item). Each difference is **shrinkage**, a **shortage**, or part of each: a crate that came back lighter goes to shrinkage, anything missing to shortage, and both can be changed. Fields: Shrinkage Adjustment GL Account, Shortage Receivable GL Account, the cashier, sales rep or customer charged, Transferred by, Checked by, Received by. Saving enters the transfer back (crates whole), an adjustment for the shrinkage (to the adjustment account, at average cost) and a **Shortage Charge** for the shortage. Buttons: New closing, Reset, Save, Save & New, Close; a closing is voided as a whole.
- **Shortage Charges:** a shortage is a receivable of the employee **as a customer**, at cost, on account 1120 Shortage Receivable - Employees. It is not a sale (no sales, VAT or cost of goods sold). The page lists every charge with what each person still owes; **Receive Payments** collects them and shows the sales representative's name.
- **Sales representatives:** the Sales Rep list has a Kind (Sales representative, Van salesman, Cashier). Each person is also a customer of type Employee, made by the system. The sales rep box of the customer form, the closing and the adjustment has **Add new sales representative**, so the form is never left. A site can name the van salesman or cashier answerable for it.
- **Adjust Quantity/Value on Hand:** **Display Inventory Balances** lists every item of the site that is above or below zero (items at zero are left out); remove the lines not adjusted. **Shortage charged to** puts the decreases on a Shortage Charge for the cashier or sales rep instead of the adjustment account.
- **Reports** (Inventory → Reports → Shortage and Shrinkage Reports): Inventory Transfer Closing Register, Shortages by Item, by Site and by Sales Representative, Shortage Detail, Shrinkage by Item, Shrinkage Detail.

The User's Manual (Help button on every page) has a chapter on all of this: **8. Distribution and Crates**.

### Updating from the previous version (v21)

No database update: copy the new program files over the old ones (back up first). Nothing changes in the tables (MySQL 5.5 as before). If you are coming from v15 or earlier, run the v16 database update below too.

What is new:

- **POS Sales - Detailed DSP Report: the amount of each payment type.** A sale paid more than one way no longer reads *GCash, Cash* in Payment Mode: it shows each payment type with the amount it took on the receipt, in the order they were taken, for example *GCash: 5,000.00, Cash: 2,279.08*. The amounts add up to the receipt's total (the cash is what stayed in the drawer, after the change). A payment type used twice on one sale (two GCash references) is added up. Every line of that sale shows the same, as it shows the same DR No. and customer. A sale paid one way still shows only its name (*Cash*), a sale charged to an account still shows *Credit*, and a return refunded two ways shows *Cash refund: 200.00, GCash refund: 1,500.00*. The same in the spreadsheet, the PDF and in print.
- **POS Sales by Transaction No. (detail)** shows its Payment column the same way.
- The User's Manual: Payment Mode under POS Sales - Detailed DSP Report, and Payment under POS Sales by Transaction No. (Point of Sale chapter).

### Updating from v20

No database update: copy the new program files over the old ones (back up first). The new choice is kept with the other settings, so nothing changes in the tables (MySQL 5.5 as before). If you are coming from v15 or earlier, run the v16 database update below too.

What is new:

- **POS receipts: Receipt printing.** System Administration > Company, Security & Closing Date > POS receipt wording has a new choice, **Receipt printing**:
  - **Display name, price and amount** (the standard, as before): each item of a POS sale, charge or return is printed by its display name (*Whole Chicken, Fresh Chilled, Bag*), with its quantity, price and amount under it.
  - **Item code, price and amount**: each item is printed by its item code (*WCK-FC*) instead, with the same quantity, price and amount, for a shorter receipt.

  It applies to the receipt on the screen, to the paper printed from it, to reprints from POS Receipts, Returns & Voids and to the Bluetooth roll printer (its Test print shows sample codes too). An item group shown as one line is named by the group's display name or code; a line without an item keeps its description. The change is recorded in the audit trail by its wording.
- The User's Manual: Receipt printing under POS receipt wording (System Administration chapter) and under The receipt (Point of Sale chapter).

### Updating from v19

No database update: copy the new program files over the old ones (back up first). Nothing changes in the tables (MySQL 5.5 as before). If you are coming from v15 or earlier, run the v16 database update below too.

What is new:

- **Fixed: Dispatch Inventory now shows the whole stock of a date group.** With production and expiry dates followed, the date groups under a line of an item kept in crates showed only their loose kilos as **On hand**, so a site with 31.00 kg (16.25 kg of it in crates, 14.75 kg loose) read 14.75 on the dispatch, against the Inventory Center's figure, and typing that figure was refused. Each group now shows **On hand** (all its stock, as the Inventory Center counts it), **In crates** (with the number of crates) and **Loose**, and the line says how much of it is in crates. Only the loose kilos are typed in Qty to dispatch; the crates go with the **Crates** button.
- **Fixed: crates and loose kilos on one dispatch line.** A line that had crates chosen dropped the loose kilos typed under its date groups when it was saved. The line now sends both: its Qty to dispatch is the crates and the loose kilos together, and both are recorded with the dates of the group. Edited, such a dispatch comes back as one line, and saving it unchanged moves nothing. Typing more than the loose kilos of a group is marked on the box and refused with a message that says how much is loose and how much is in crates. **Transfer Inventory** had the same two faults and is fixed the same way.
- **Editing a dispatch:** On hand at source and the date groups count back what the dispatch already sends; the line now says so (*On hand counts the 14.75 kg this dispatch sends now*), and the tooltip of On hand at source gives the site's stock without it, as the Inventory Center shows it.
- **POS receipts: the crates in a tooltip.** A line sold from crates no longer reads *78.5 kg from 5 crates*. It shows the kilos and the price (*78.5 kg x 165.00*); holding the pointer over the kilos (or tapping them on a phone) lists the crates that make them up, each with its number, kilos and expiry date, and the total. The same on the POS sale opened from POS Receipts, Returns & Voids, and on a charge invoice made at the POS.
- **Printed POS receipt: the unit price.** The roll printer prints each line as quantity x unit price and the amount (*71.74 kg x 160.00   11,478.40*) instead of *71.74 kg from 4 crat…*. A line too long for the paper puts the quantity and price on their own line and the amount under it, so the price is never cut off.
- The User's Manual: Sending a date group: its crates and its loose kilos (Dispatch Inventory, Distribution chapter, with a note under Transferring crates), and the crates of a line and the printed unit price under The receipt (Point of Sale chapter).

### Updating from v18

No database update: copy the new program files over the old ones (back up first). Nothing changes in the tables (MySQL 5.5 as before). If you are coming from v15 or earlier, run the v16 database update below too.

What is new:

- **Fixed: the POS Register now counts the stock in crates.** With production and expiry dates followed, an item kept in crates was listed at the register with only the loose kilos of each date group (a van with 81.52 kg in the Inventory Center showed 35.1 kg), and a date group held only in crates was not offered at all, until the crates were converted to kilos. Each date group is now listed with all its stock at the counter, in crates and loose, as the Inventory Center counts it, and says how much of it is in crates (*stock 60 (45.85 kg in 3 crates)*); a group held only in crates is listed too. Choosing a group with more than its loose kilos opens the crate window with that group's crates first and the kilos already taken from them; a line sold from crates shows their expiry dates. Nothing in the stock or the books changes: it was only what the register offered.
- **DSP Sales & Collection Report: one, two or all DSPs and sales representatives.** The DSP / cashier box is now a list of tick boxes (**All DSPs and sales representatives**, a tick for each group, a tick for each person). Two or more ticked give one report of them together: each line names whose it is, the Cash Summary is everyone's, and a **Summary by DSP / Sales Rep** gives each person's cash/GCash/bank sales, credit sales, collection, cash to remit and post-dated checks. Print prints it as shown. One person ticked gives the report as before.
- **Post-dated checks on the DSP Sales & Collection Report.** A new box, **Post-Dated Checks Received**, lists the post-dated checks the DSP received that day (customer, bank and check number, date of the check, amount). They are not payments yet, so they are **not in the Cash Summary** (a note under it says so); each is recorded as a collection on its date, as before. One DSP's report still prints on one A4 page.
- The User's Manual: the combined report and the post-dated checks under the DSP Sales & Collection Report (Point of Sale chapter), and the crate stock at the register under At the POS Register (Distribution chapter).

### Updating from v17

No database update: copy the new program files over the old ones (back up first). Nothing changes in the tables (MySQL 5.5 as before). If you are coming from v15 or earlier, run the v16 database update below too.

What is new:

- **Inventory Dispatches: From site and To site filters.** Two boxes beside the dates. **From site** keeps the dispatches that took stock out of that site (a dispatch gathering stock from several sites is found under each of them); **To site** keeps the dispatches to that van or outlet. Choose one or both and press **Filter**; **Export** saves what is listed. The Inventory Transfers list has the same two filters. On a phone the filters line up two to a row.
- **Inventory Center: the sites behind a quantity.** In the transaction history, hold the pointer over a **Qty** (tap it on a phone) and a tooltip shows the document with its **From site** and **To site**: for a transfer or dispatch, where the stock left and where it went (a dispatch line from its own site); for a bill, sale or adjustment, the site the stock came into or left. Works at all sites and at one site.
- The User's Manual: the filters under Transfer Inventory (chapter 7) and Dispatch Inventory (chapter 8), the tooltip under the Inventory Center's transaction history.

### Updating from v16

One database update, `database/migrations/2027_07_12_crate_parts.sql`, adds the table `crate_parts` (the kilos of each production / expiry date in a crate filled from two date groups) and an audit trail line saying it was run. No existing table, column or record changes; a crate with one date has no rows there and works as before. It is written for MySQL 5.5 (InnoDB, utf8mb4) and can be run twice safely.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).

What is new:

- **Inventory Center: Do not show items with zero balance.** A tick box under the search box of the item list. Ticked, the items with nothing on hand are left out: at the site chosen in the site box, or at all sites together. An item below zero still shows. The count says how many are not shown (*14 item(s); 1 with zero balance not shown*), and the page remembers the choice on the browser until it is unticked.
- **Two expiry dates in one crate.** In the Kilos to Crates window (Dispatch Inventory and Convert Kilos to Crates) the production / expiry groups are now tick boxes. Tick two groups (or more) of the same item and the crates are filled from them in turn, the earliest expiry first; the crate in which a group runs out takes the rest of its weight from the next group and keeps both dates, with the kilos of each. The window shows under each crate's weight the dates it gets (*Exp. 01/10/2027 6.00 kg + Exp. 02/20/2027 4.00 kg*), what each group keeps loose, and how much is short when the crates hold more than the groups.
  - Kilos taken out of such a crate (sold by the kilo, short at the closing, adjusted down) come off its earliest date first, then the next; kilos put back go back into the date being emptied. The date groups of every site keep agreeing with what the crates hold; sent or sold whole, the crate takes each of its dates with it.
  - The crate's own dates are those of its earliest date, so it is listed and picked by that date. The crate page shows both dates and a table *Two dates in this crate* (put in and left of each); the Crate Center, Convert Crates to Kilos, Move Crates to Another Site and the crate window of a dispatch or sale list both dates with their kilos; Inventory Transfer Closing and the document lines give both expiry dates.
  - Editing a dispatch brings such crates back on one line with both groups ticked, so saving unchanged keeps the same crates.
  - Convert Kilos to Crates with a dated group and the group without dates ticked: only the kilos taken from the group without dates are given the dates typed (a date change recorded for them), then the crates are filled.
- The User's Manual: *Do not show items with zero balance* under the Inventory Center in chapter 7, and *Two expiry dates in one crate* in chapter 8.

### Updating from v15

No database update: copy the new program files over the old ones (back up first). Nothing changes in the tables (MySQL 5.5 as before).

What is new:

- **Edit an Inventory Dispatch**, including one that sent crates whole or filled crates from loose stock (Kilos to Crates). The view of every dispatch that is not void has **Edit**. The form opens as the dispatch was saved: the crates sent whole are back on their lines and ticked in the crate window, the filled crates are on their Kilos to Crates line with their numbers, heads and weights, and On hand at source, Stock at the sites and the crate window count back what the dispatch took. Save changes sends the stock again and keeps the number:
  - a crate kept as it was stays where it is and keeps its line, even when the van or outlet has sold from it since (that sale is not touched);
  - a crate taken off goes back to the site it left; a filled crate taken off or typed with another weight becomes loose stock again (and is filled again with its number); a crate added is sent;
  - a crate sold from or moved again since cannot be taken off, filled again or sent to another site: the message names the crate and the document that used it.
- **Edit an Inventory Transfer Closing**: **Edit** on a posted closing opens the closing form with the lines it closed ticked, each with the balance it closed and what was typed on it (the other lines are what the site holds now). From stays; To, the date, the person, the accounts, the names, the remarks and the lines can change. Save changes keeps the closing's number and records its transfer, shrinkage adjustment and shortage charge again with the same numbers; a document no longer needed is voided, one newly needed is made. A shortage keeps the unit cost it was charged at; a shortage charge with a payment applied keeps its amount and its person. Lines left as they were keep what happened to their crates since.
- Both edits ask for a **Reason for the change**, kept in the audit trail with what changed.
- Dispatch Inventory: the total line counts crates and sacks by their own words (*2 crates, 1 sack*); the crate window shows the weights of saved crates as the scale reads them (12.50).
- The User's Manual: *Editing a dispatch* and *Editing a closing* in chapter 8.

### Updating from v14

One small database update, `database/migrations/2027_06_28_kilos_and_sacks.sql`, adds the ready-made U/M set **Kilos and sacks** (kg, and `SCK`, *Sack (weight varies)*) when the company has no set of that name yet, and a marker setting so it is added once. No table or column is added and no existing record changes. It is written for MySQL 5.5 and can be run twice safely. The v12 update `2027_06_14_dispatch_requests.sql` must be in already; **Database updates** runs them in order.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).
4. Give each item that comes in sacks of varying weight the U/M set **Kilos and sacks** (Inventory → Item List), before it is received in sacks.

What is new:

- **Do not show items with zero balance** on the New Dispatch Request form, beside *Only the items I request*, ticked at first: the items with nothing left to request in any unit (no stock at the warehouses, or all of it asked for already) are hidden, so the DSP scrolls only through what can be had. An item with a quantity typed in this request always shows. The form remembers the choice on the browser.
- **Kilos and sacks**, the same concept as Kilos and crates: an item whose sacks hold different kilos is received sack by sack (number, kilos, production and expiry dates) at Pick-Up Supplier Items, Receive Items and Enter Bills; the system keeps a record of every sack in stock; sacks are moved, dispatched (Find figure, oldest first), sold whole or by the kilo at the POS and on invoices, filled from loose stock, converted to kilos, adjusted sack by sack and closed out like crates. The Crate Center lists them (*4 sacks*, *Sack no.*, a sack's own page *Sack 204*) and the Crates Remaining report counts them.
- The screens call them sacks: the crate window (*Find a sack number*, *Sacks needed*, *Save sacks*), the line buttons (*Sacks*, *1 sack*), the document lines (*Sack 204 (25.19 kg)*), the transfer and dispatch slip (*Sack#*, *1 sack*), Supplier Allocation and Pick-Up (*6 of 6 sacks*), Dispatch Requests (a **Sacks** line and total next to Crates, *2 sacks* in the list), Dispatch Allocation, Stock at the sites (*In crates / sacks*) and the DSP Sales & Collection Report. Where crates and sacks are counted together, the heading reads **Crates / sacks**.
- **U/M Set List:** the unit option is now **Varies (crate / sack)**, and units that vary are listed with *(varies)*. Any set of your own works the same way: a varying unit named *Sack* (or coded `SCK`) is read as sacks, any other as crates.
- The demo company has an item kept in sacks, **FET-SK Chicken Feet, Frozen, Sack**, received from Northfield Poultry Corp. today and partly dispatched to the Naga Outlet.
- The User's Manual: *Kilos and sacks* in chapter 8 (Distribution and Crates), the zero-balance filter under *Placing a request*, and the U/M Set List in chapter 7.

### Updating from v13

No database update: copy the new program files over the old ones (back up first). `2027_06_14_dispatch_requests.sql` (v12) must be in already; **Database updates** shows it if it is not.

What is fixed and new:

- **The DSP / cashier box on Dispatch Requests.** The DSP of a request used to be read only from the site: when the van salesman or cashier was on the Sales Rep List but not named as answerable for the site on the Inventory Site List, the form only said *No DSP set on this site* and gave no box to choose from. The request form now has a **DSP / cashier** drop-down (type to search) listing everyone who can take stock out, whatever Kind they have on the Sales Rep List: the van salesmen and cashiers (and anyone answerable for a site) first, then the other sales representatives, then the **POS users not on the Sales Rep List yet** (a cashier set up only as a user with a POS site or the Cashier role). **Add new sales representative** adds someone from the box itself.
- It starts with the person answerable for the site; else the cashier whose POS site it is; else the user placing the request when they are a DSP. A DSP must be chosen to submit. When the site has no DSP yet, **Also make them the DSP / cashier of** the site (ticked) names the person chosen on the Inventory Site List, so the next request, the transfer closing and the reports start with them. A POS user chosen is added to the Sales Rep List (van salesman for a van site, else cashier, linked to the user, and kept as a customer for shortages like everyone on the list).
- The DSP is kept on the request; requests saved before without one show the site's DSP (Dispatch Requests, Dispatch Allocation, Dispatch Inventory, Unserved Dispatch Requests and its DSP / cashier filter).
- **DSP Sales & Collection Report**: the DSP / cashier box lists the same people in the same groups, a POS user not on the Sales Rep List included (their counter sales); a cashier still sees only their own report.
- **Unserved Dispatch Requests**: the DSP / cashier filter lists everyone on the Sales Rep List.
- **Inventory Site List**: the field is now named **DSP / cashier answerable (van salesman or cashier)** and the column **DSP / cashier**, so it is clear where a site's DSP is set.
- **"There is no outlet or van site you may request stock for" for a cashier ticked for their site.** The sites ticked on a user (System Administration > User Accounts > Inventory sites the user may work at) used to be cut down to the sites the user's roles also list: the Cashier role of the demo company lists only the Naga Outlet and the Legazpi Depot, so a cashier ticked for DSP1 was left with no site at all (no Dispatch Requests, no POS Register at DSP1). Now **the sites ticked on the user decide** where they work, even when a role is limited to other sites; a role's site list applies to its users who have no site ticked. Effective Access shows the result.
- **A site left with the Type Warehouse** (the type a new site starts with) can be requested for when it has a **DSP / cashier answerable** or a **POS terminal**. Such a site never gives stock to itself (it is left out of its own warehouse columns and the allocation refuses it). When no site can be chosen, the page now says why (the user's sites are warehouses, or the user has none) and what to set.

### Updating from v12

One database update, `database/migrations/2027_06_14_dispatch_requests.sql`, adds four tables (`dispatch_requests`, `dispatch_request_lines`, `dispatch_allocations`, `dispatch_request_txns`), the number series `DRQ-` and four pages, and gives the pages to the roles that already have the pages next to them (Dispatch Inventory, the POS Register, the Transfer Reports and the POS Sales - Detailed DSP Report). No existing table, column or record changes. It is written for MySQL 5.5 (InnoDB, utf8mb4, like the other tables) and can be run twice safely. Run `2027_05_31_pos_dsp_report.sql` (v11) first if it is not in yet; **Database updates** runs them in order.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).
4. Make sure each warehouse or cold storage the DSPs order from has the site type **Warehouse**, and each outlet and van store names its cashier or van salesman (Inventory → Inventory Site List). A cashier's user is linked to their name on the Sales Rep List.

What is new:

- **Dispatch Requests** (Inventory → Dispatch Requests): the **DSP/Cashier Dispatch Request** form of the sheet, with **DATE REQUESTED**, **ITEM CODE**, **UNIT**, **WAREHOUSE STOCKS AVAILABILITY** (one column per warehouse, with its name), **TOTAL**, **SUBMITTED REQUEST** (what the other DSPs and cashiers asked for the same date), **AVAILABLE BALANCE** (Total less Submitted) and **PLACE REQUEST**, and the **TOTALS** of KILOS and CRATES. Every unit of an item's U/M set has its own line: kilos and crates, packs, crates and a box of 20 packs, kilos and a sack of 25 kg, pieces, dozens and a bundle of 100. A line asking for more than is left is flagged; units that are packages take whole numbers. **Save & Submit Request** and **Edit Submitted Request** (until the stock is dispatched); one request per site and date, numbered DRQ-; Cancel with a reason; Print.
- **Dispatch Allocation** (Inventory → Dispatch Allocation): the **Dispatch Form**. For a date, every DSP's request side by side with what each warehouse gives it, by crates, by kilos or in the unit asked for, against what is **left at the warehouses** (it changes as you type; crates must be on hand). **Fill from requests** shares the stock out as far as it goes. Saving marks the requests Allocated.
- **Dispatch Inventory** is connected to the allocation: the list shows **Allocated requests to dispatch**, and **Prepare dispatch** opens a new dispatch already filled in with the DSP's items and quantities from each warehouse, the oldest crates picked (the oldest good dates when dates are kept), the To site and the memo. Check, change if needed and Record dispatch. The dispatch is linked to the request; a request can go out in several dispatches; voiding one puts its quantities back as not sent.
- **Unserved Dispatch Requests** (Inventory → Reports → Transfer Reports): the dispatch requests less the actual dispatches, to document the opportunity losses: Date, Request No., DSP / Cashier, Item Code, Item Description, Unit, Requested, Allocated, Dispatched, Unserved and **Est. Sales Lost** (the unserved quantity at the selling price), with a TOTAL. Filtered by **date**, **DSP / cashier** and **item** (and site); **Export to spreadsheet** (Excel) or **Export to CSV**.
- **DSP Sales & Collection Report** (Point of Sale → Reports), the company's form: logo, company name, address, contact number and e-mail; **DSP SALES & COLLECTION REPORT** and the **DATE**; **CASH/GCASH/BANK SALES** and **CREDIT SALES** (NAME, U/M, AMOUNT: each customer, the quantity sold summarized by unit of measure, the amount per unit); **COLLECTION** (NAME, PAYMENT TYPE, AMOUNT); **CASH SUMMARY** by payment type (sales and collection) with the TOTAL; **PREPARED BY** with the DSP's printed name over *DSP signature over printed name*, and **CASH RECEIVED BY** *Accounting/Finance*. Filtered by date and DSP / cashier; a cashier sees their own. Prints on A4 with blank lines to write in.
- The User's Manual has the new pages (chapter 8, Distribution and Crates, and chapter 9, Point of Sale).

### Updating from v11

One small database update, `database/migrations/2027_05_31_pos_dsp_report.sql`, adds the report page **Point of Sale → Reports → POS Sales - Detailed DSP Report** and gives it to the roles that already have POS Sales by Transaction No. (detail) or POS Sales by Item (in the demo: Accountant, POS Supervisor, Auditor). No table or column is added and no record changes. It is written for MySQL 5.5 and can be run twice safely. Run `2027_05_17_pos_check_tender.sql` (v10) first if it is not in yet; **Database updates** runs them in order.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).

What is new:

- **POS Sales - Detailed DSP Report** (Point of Sale → Reports, under POS Sales by Transaction No.), in the format of the company's DSP sheet: **Date, Item Code, Item Description, Payment Mode, Memo, DR No./Invoice No., Customer Name, Price, Ave. Cost, Qty, Unit of Measure, Total Product Price, Total Product Cost, Margin, Cashier**, one line per item, and a **TOTAL** line with the price, cost and margin. Headed with the company name, the title and *From ... To: ...*.
- What it lists: every sale at the POS Register and the FB POS. **Payment Mode** is the payment type (Cash, BPI, GCash, Check ...; a split payment names each), **Credit** for a sale charged to the customer's account at the counter, and a return is a negative line ("Cash refund"). Voided and suspended sales are left out. An item group is one line at the group's price. A crate sold by the kilo shows the kilos and the kilo price.
- **Total Product Price** is the line's amount (after discounts, before VAT); **Ave. Cost** is the cost of the line divided by its quantity; **Total Product Cost** is what the line took out of inventory; **Margin** = Total Product Price − Total Product Cost. The cost columns are shown only to users who may view costs.
- Filters: **Site, Terminal, Cashier, Item, Customer** and the dates (Today to start with). Print and Save as PDF come out sideways; **Export to spreadsheet** keeps the heading rows above the columns. Modify Report adds Time, Transaction No., Discount, VAT, Total with VAT, Site and Terminal.
- The cashier's **Note** on the register is now kept on a sale charged to an account too, so it shows in the Memo column.

### Updating from v10

One small database update, `database/migrations/2027_05_17_pos_check_tender.sql`, puts the payment type **Check** on the POS Register and the FB POS (once: if you take it off the POS later, running the file again leaves it off). No table or column is added. It is written for MySQL 5.5 and can be run twice safely. Run `2027_05_03_payment_types_checks.sql` (v9) first if it is not in yet; **Database updates** runs them in order.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).

What is new:

- **Check as a payment option of the POS Register and the FB POS**, last under the other options. A Check amount opens the check's **Check date**, **Check number** and **Bank**, as on *Customer paying an account balance*. The sale can be paid by check alone or with cash (the change comes from the cash) or a bank.
- **Only a check dated today or earlier is accepted for a sale** (the goods leave the store at once), and only from a customer on the list; the register says so and stops the sale otherwise. A post-dated check still pays an account balance.
- The check goes to the Check payment type's G.L. account (Undeposited Funds unless linked otherwise), is listed with the payments on **Make Deposits**, and is kept with the sale on **Customer Checks** and the **Check Registry** (On Date), where it is marked Cleared or Returned. The receipt shows the check's bank, number and date.

### Updating from v9

One database update, `database/migrations/2027_05_03_payment_types_checks.sql`. It is written for MySQL 5.5 and can be run twice safely. It:

- renames five payment types to the banks the company is paid through: Credit/Debit Card → **BPI**, Maya → **Metrobank**, Gift Voucher → **EastWest**, P.O. Card → **Gotymebank**, Bank → **BOC** (each only when no type has the new name yet). They become bank payment types, linked to the Bank account whose name carries the bank's name when exactly one does; the others wait for you to link them (until then their payments go to Undeposited Funds);
- keeps, on every POS tender already recorded, the account it was posted to (a new column `pos_tenders.account_id`), so a past sale never moves to another account;
- adds the table `customer_checks` (the checks received from customers);
- adds Point of Sale → Setup → **Payment Types & G.L. Accounts**, Customers → **Customer Checks**, Customers → Reports → **Check Registry** and **Collections by Cashier / User**, given to the roles that already have the pages next to them.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).
4. Open **Point of Sale → Payment Types & G.L. Accounts** and choose the G.L. account of each payment type (create the bank accounts in the Chart of Accounts first if they are not there).

What is new:

- **Payment types BPI, Metrobank, EastWest, Gotymebank and BOC** on the POS Register, the FB POS and every payment form.
- **Payment Types & G.L. Accounts** (Point of Sale → Setup): link every payment type to a General Ledger account chosen from the Chart of Accounts. That account is debited every time a payment of the type comes in: POS sales (a return credits it), customers paying an account balance at the counter, Receive Payments and Enter Sales Receipts, where **Deposit to** follows the account and is locked. Rename, add, take off the POS or deactivate payment types on the same page.
- **Customer paying an account balance** (POS Register and FB POS): choose the customer and the **outstanding invoices** appear (earliest due first, overdue in red); tick the invoices being paid and the **payment details** appear, with the amount already filled in. The payment goes to the invoices ticked, the receipt shows each invoice it paid.
- **Checks** (POS account payments and Receive Payments): **Check date**, **Check number**, **Bank** and the amount. A check dated today or earlier is a payment at once. A **post-dated check is not a payment**: only its receipt is kept (an acknowledgement slip at the POS), it is listed on the cashier's report and shift as **Receipt of Post Dated Check** with its details, and when its date arrives the system records the payment (dated the check date, applied to the invoices chosen) and its journal entries, the first time anyone opens the system that day.
- **Customer Checks** (Customers): every check with its status (Pending, On Date, Cleared, Returned); mark checks **Cleared** (several at once) or **Returned** (the amount goes back on the customer's account with a statement charge, credited to the bank it was deposited to), set back, record a due payment, or remove a post-dated check given back.
- **CHECK REGISTRY** (Customers → Reports): Customer Name, Bank, Check Number, Check Date, Amount and Status (Pending when post-dated, On Date when its date is on or before today, Cleared when deposited and honored, Returned when deposited and dishonored), from the POS and from Receive Payments.
- **Collections by Cashier / User** (Customers → Reports): what each cashier or user collected, by payment type, and the post-dated checks they received. **POS Sales by Cashier & Payment Method** and the shift's X- and Z-readings also list the account payments and the **Receipt of Post Dated Check**.

### Updating from v8

One small database update, `database/migrations/2027_04_19_transfer_reports.sql`, adds the two Transfer Reports and gives them to the roles that already have Transfer Inventory, Dispatch Inventory or the Inventory Movement Summary report. No table or column is added and no record changes. It is written for MySQL 5.5 and can be run twice safely.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).

What is new:

- **Dispatch Inventory from many sites to one.** **From sites** takes one site or several; each line names the site it leaves from (with the site's coloured marker), and everything arrives at the one To site. Each line takes its stock, its production and expiry date groups and its crates from its own site. Dispatches recorded before keep working as they are.
- **Stock at the sites** on the dispatch form lists what each site chosen holds, item by item, with the site's marker on every row, its crates, its loose stock and its earliest expiry. **Filter by item code or name** narrows it; pressing a site's name hides or shows its rows; **Add** puts the item on a line from that site.
- **The POS receipt of a transfer or dispatch**: **Group by Item code** (a subtotal of crates and kilos under each item code, and the site's code beside each row of a dispatch from many sites) or **Group by Site** (a heading and a subtotal per site). Print, the Bluetooth printer and Save as PDF follow the layout chosen.
- **Inventory → Reports → Transfer Reports**: **Transfers by Item Code** and **Transfers by Site**, with the production and expiry dates each line went with and the days it had left when it was sent.

### Updating from v6

No database update is needed: copy the new program files over the old ones (back up every company database first, as always).

Version 5's **Put in agreement with the crates** could take production and expiry dates off stock that had them: when crates without dates held more than the stock without dates, it moved kilos received with their dates into *No production or expiry date*, so a bill of 1,100 kg with its dates showed on Dispatch Inventory (Kilos to Crates) partly as stock without dates. v6 never does that, and puts it back:

1. Open **Inventory → Production and Expiry Dates** (All sites). Items whose stock came in with dates but shows without them are listed in a box at the top, with the quantity.
2. Press **Take the dates from the documents**. The date changes of v5 that took the dates off are voided, stock recorded without the dates its document line carries gets them, and crates without dates get the dates of the stock they hold. The quantity and value on hand do not change and nothing is posted to the books.
3. What is still without dates came in without them (a beginning inventory, for example): give it its dates with **Give dates** where they are known.

The Kilos to Crates window of Dispatch Inventory and Convert Kilos to Crates also says how many of the kilos without dates came in with dates, with a link to that page.

### Updating from v4 (Production and Expiry Dates)

Production and Expiry Dates needs one small database update, `database/migrations/2027_04_05_production_expiry_dates.sql`. It adds the page and gives it to the roles that already have Adjust Quantity/Value on Hand; no table or column is added and no record changes. It is written for MySQL 5.5 and can be run twice safely. Installations that do not have Dispatch Inventory yet run `2027_03_22_dispatch_inventory.sql` (below) first.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import).
4. Open **Inventory → Production and Expiry Dates**. Stock received or moved in crates before v5 may show crates whose dates the stock does not carry: press **Take the dates from the documents** if it is offered, then **Put all in agreement with their crates**. Stock that came in without dates (old imports, or before tracking was switched on) is listed with the documents it came from; give it its dates with **Give dates** where they are known.

### Updating from v3 (Dispatch Inventory)

Dispatch Inventory and Convert Kilos to Crates need one small database update, `database/migrations/2027_03_22_dispatch_inventory.sql`. It adds the number series DSP- and the two pages, gives them to the roles that already have Transfer Inventory and Convert Crates to Kilos, and changes no record. No table or column is added. It is written for MySQL 5.5 and can be run twice safely.

1. Back up every company database.
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies**. Without the platform, import the file into each company database in phpMyAdmin (Import). Until it is run, the program shows a page saying the update is needed.

Installations of the first version need the update below first, then this one.

### Updating an installation of the first version

The database of a Distribution System already in use needs one update, `database/migrations/2027_03_08_van_closing_shortages.sql`. It adds the closing tables, the van salesman and cashier kinds, account 1120, the Employee customer type, the number series TC- and SHC-, the new pages with their access, and keeps every record. It is written for MySQL 5.5 and can be run twice safely.

1. Back up every company database (System Administration → Backup & Restore, or phpMyAdmin Export).
2. Copy the new program files over the old ones.
3. Log in as `superadmin` and open **Database updates**: press **Update all companies** (or update one company). Without the platform, import the file into the company database in phpMyAdmin (Import) instead. Until it is run, the program shows a page saying the update is needed and nothing can be changed.

## 7. The accounting base

Everything in G-SMaRT Accounting is included and unchanged in its logic:

- **Financial:** chart of accounts, journal entries, classes, memorized transactions, budgets, trial balance, balance sheet, income statement, comparative statements, cash flows, general ledger, subsidiary ledgers.
- **Fixed Assets** with depreciation, maintenance and preventive maintenance.
- **Customers:** estimates, sales orders, invoices, sales receipts, statements, payments with withholding, credit memos, forecasts, A/R reports.
- **Vendors:** purchase orders, receiving, bills, pay bills with withholding, advances, debit memos, receipt management, A/P reports.
- **Inventory:** items, U/M sets, sites, transfers, adjustments, builds, processing orders, physical counts, price levels, production and expiry dates, weighted-average costing, inventory reports.
- **Point of Sale:** POS Register and FB POS, shifts, split tenders, suspend and recall, returns and voids with supervisor approval or approval codes, X/Z readings, cash count sheet, Bluetooth receipt printing.
- **Banking:** checks, cash vouchers, deposits, transfers, reconciliation. **BIR Reports:** withholding tax table, Form 2307 and the VAT and withholding registers.
- **Community:** chat channels, private messages, questions and inquiries.
- **System Administration:** users, roles, page access per role and per user, special permissions, company settings, closing date, imports from Excel workbooks (.xlsx templates with drop-down lists) and CSV files, backup and restore, and an audit trail that cannot be edited or deleted (MySQL triggers block it).
- **Reports:** filters, drill-down, export to Excel (.xlsx), print, PDF, memorize, scheduled e-mail, and Modify Report layouts. Every list and report export is an Excel workbook.

## 8. The interface

The look is built around a cold-chain warehouse: a freezer-navy menu rail, frost-white work surfaces, cold blue actions and crate yellow as the one accent, with a weighing-scale readout wherever kilos add up. The type is Barlow (Barlow Semi Condensed for titles) with Share Tech Mono only for scale figures and crate numbers. Buttons press in; the log-in page stacks crates onto a scale. Motion is limited to page arrival, the navigation progress bar, window openings and the scale count, and it switches off when the device asks for reduced motion. Every page works on a phone: the menu becomes a panel, wide tables scroll inside their own box, and the pick-up page turns each item into a block.

Styles: `assets/css/app.css` (layout and components) and `assets/css/theme.css` (the theme). Scripts: `assets/js/app.js`, `assets/js/theme.js`, `assets/js/crates.js` (the crate window), `assets/js/pwa.js` (installing the app). The stylesheets and scripts are addressed with `?v=<release>.<file date>`; raise `ASSET_RELEASE` in `app/helpers.php` to make every browser load them again.

### Installing it as an app

The system installs as an app (a PWA) on phones, tablets and computers: an icon that opens it in its own window, without the browser's address bar. No app store and nothing to build.

- **Install app** in the top bar and **Install the app** on the log-in page. Chrome, Edge and Android open their own install window; where the browser does not offer one, the button shows the steps for that browser (iPhone and iPad: **Share > Add to Home Screen**). Both are hidden inside the installed app.
- **It needs https.** Browsers install apps, and run the app's service worker, only from an `https://` address or from `localhost` on the server itself. Opened as `http://192.168.x.x/gsmart-distribution/` on an office network, the system works as before but cannot be installed; the button then says so. Give the server an https address (a certificate) for phones and other computers.
- **Nothing private is stored on the device.** Pages are never cached: every page comes from the server. Only `assets/` is cached (stylesheets, scripts, fonts, icons), so the app opens quickly. With no connection, `offline.html` says so with a **Try again** button. Saves, log-ins, uploads and downloads are never touched.
- **Files:** `manifest.php` (name, colors, icons; the name is the one in `config/config.php`), `sw.js` (the service worker), `offline.html`, `assets/icons/` (the app's initials on the menu-rail navy), `assets/js/pwa.js`, `app/Pwa.php`. Change `VERSION` in `sw.js` whenever `offline.html` changes. Nothing is added to the database.

## 9. Configuration and maintenance

- **`config/config.php`:** database connection, time zone (`Asia/Manila`), currency, app name. The platform database is the company database name followed by `_master` unless `'master' => ['name' => '...']` is added. Set `APP_DEBUG=1` only while troubleshooting.
- **System Administration → Company, Security & Closing Date:** company details and logo, password rules, lockout, session timeout, negative-stock rule, production and expiry dates, closing date.
- **Scheduled report e-mails:** run daily: `php tools/send_scheduled_reports.php` (cron) or `C:\xampp\php\php.exe C:\xampp\htdocs\gsmart-distribution\tools\send_scheduled_reports.php` (Task Scheduler).
- **Backups:** System Administration → Backup & Restore, or `php tools/export_sql.php --out=backup.sql` (add `--with-master` to include the platform database). Back up the platform database together with every company database.
- **`storage/`** must be writable by the web server: receipts, logos, maintenance pictures, backups, signature keys, and `storage/platform/multi_company.json`, which switches multi-company on. Every company after the first keeps its files under `storage/companies/c002/` and so on.

## 10. nginx

```nginx
root /var/www/gsmart-distribution;
index index.php;
location ~ ^/(app|config|database|modules|storage|tools|views)/ { deny all; }
location ~ /\.  { deny all; }
location ~ \.(sql|md)$ { deny all; }
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/php8.2-fpm.sock; }
```

## 11. MySQL 5.5 notes

Both .sql files and `database/schema.sql` follow the MySQL 5.5 rules: at most one `TIMESTAMP ... DEFAULT CURRENT_TIMESTAMP` per table, no JSON columns, no generated columns or fractional seconds, and every indexed text column within 767 bytes in utf8mb4. Automatic "created" dates are `TIMESTAMP` (up to 2038-01-19); business dates are `DATE`. Tested by importing both files on MariaDB and checking every page.

`database/migrations/` holds the upgrade scripts of the accounting base, `2027_03_08_van_closing_shortages.sql` for a Distribution System database of the first version and `2027_03_22_dispatch_inventory.sql` for Dispatch Inventory and `2027_04_05_production_expiry_dates.sql` for Production and Expiry Dates (section 6). A new installation is made from the .sql files (or `tools/install.php`) and needs none of them.

## 12. Folder structure

```
index.php, login.php      entry points (index.php?p=<page key>)
register.php              joining a company with the Company Code
platform.php              the Super Admin pages
manual.php                the User's Manual (views/manual/, assets/manual/)
manifest.php, sw.js       the installable app (offline.html, assets/icons/, assets/js/pwa.js)
sign.php                  signing a voucher from a link
app/                      core classes: DB, Auth, Access, Txn, Posting, Stock, Crates, Allocations, Report, Tenant ...
app/registry.php          every page (menus and Page Access Configuration)
app/reports/              report definitions (distribution.php: crates and allocations; variances.php: shortages and shrinkage)
modules/                  pages, one folder per module (vendors/pickup.php, inventory/crates.php, inventory/transfer_closing.php ...)
views/                    page layouts
assets/                   CSS, JavaScript, fonts, Bootstrap and icons (all local)
config/config.php         database and app settings
database/                 schema.sql, master_schema.sql, triggers.sql and the two importable .sql files
tools/                    installer, sample data, SQL export, release build, platform tools
storage/                  uploads, backups, keys and the multi-company switch (not web-accessible)
```

## 13. Before going live

- Import `gsmart_distribution_clean.sql`.
- Log in as `superadmin` and `admin` and change both passwords; deactivate the demo users you don't need.
- Set the company details (System Administration → Company, Security & Closing Date), the sites, the POS terminals and the module default accounts.
- Add your suppliers, their **Supplier Items**, and your items with a crate U/M set where stock comes in crates.
- Create a MySQL user for the system instead of `root`, with the rights in section 5, and put it in `config/config.php`.
- Use HTTPS and keep `APP_DEBUG` off.
