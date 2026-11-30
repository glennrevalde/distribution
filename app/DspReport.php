<?php
declare(strict_types=1);

/**
 * v12: DSP Sales & Collection Report (Point of Sale > Reports): one DSP's (a cashier's or a van salesman's) day.
 *
 *   Cash/GCash/Bank sales  the sales paid at once (POS sales, van sales receipts; less the returns at the counter),
 *                          by customer, the quantity of each unit of measure and its amount
 *   Credit sales           the sales charged to the customer's account (at the counter or a van invoice), the same way
 *   Collection             the customers paying their accounts, by customer and payment type
 *   Cash summary           by payment type: the sales and the collections, and the total to remit
 *
 * Whose transactions: those keyed at a POS terminal by the DSP's user (a cashier), and the others made for the DSP as
 * the sales rep of the sale (a van's sales receipt), or keyed by the DSP's user with no sales rep on them. v13: a
 * cashier set up only as a POS user (not on the Sales Rep List) is a DSP too: the transactions of the user.
 * Amounts include VAT, as the customer paid them. Voided, pending and suspended transactions are left out.
 */
final class DspReport
{
    /**
     * v13: the DSPs a user may report on, by group (DispatchRequests::dspChoices(): the van salesmen, cashiers and
     * people answerable for a site; the other sales representatives; the POS users not on the Sales Rep List yet,
     * "u12"). A user without the POS cashier reports has only themselves. [group => [value => label]]
     */
    public static function choices(): array
    {
        if (self::ownOnly()) {
            $own = self::own();
            if ($own === '') {
                return [];
            }
            $r = self::pick($own);
            return ['You' => [$own => (string)$r['name']]];
        }
        if (DispatchRequests::ready()) {
            return DispatchRequests::dspChoices();
        }
        return ['DSPs and cashiers' => array_map('strval', DB::pairs("SELECT id, name FROM sales_reps WHERE is_active = 1 ORDER BY name"))];
    }

    /** The choices in one list: value => label */
    public static function flat(array $choices): array
    {
        $out = [];
        foreach ($choices as $opts) {
            $out += $opts;
        }
        return $out;
    }

    /** May the user see only their own report? (they cannot open the POS Sales by Cashier report) */
    public static function ownOnly(): bool
    {
        return !Access::page('rpt.pos_sales_cashier');
    }

    /** The user as a DSP: their person on the Sales Rep List ("5"), or themselves when they work a POS counter ("u9"); '' */
    public static function own(): string
    {
        $uid = (int)Auth::id();
        if (!$uid) {
            return '';
        }
        $id = (int)DB::value('SELECT id FROM sales_reps WHERE user_id = :u AND is_active = 1 ORDER BY id LIMIT 1', ['u' => $uid]);
        if ($id) {
            return (string)$id;
        }
        if (DispatchRequests::ready()) {
            foreach (DispatchRequests::posUsers() as $u) {
                if ((int)$u['id'] === $uid) {
                    return 'u' . $uid;
                }
            }
        }
        return '';
    }

    /** The rep the user is (sales_reps.user_id), or null */
    public static function ownRep(): ?int
    {
        $own = self::own();
        return ctype_digit($own) ? (int)$own : null;
    }

    /**
     * The DSP of a value of choices(): id (0 for a POS user not on the Sales Rep List), name, rep_type, user_id,
     * user_name, site_id, site_name; or null
     */
    public static function pick(string $value): ?array
    {
        if (ctype_digit($value) && $value !== '') {
            return self::rep((int)$value);
        }
        if (!preg_match('/^u(\d+)$/', $value, $m)) {
            return null;
        }
        $u = DB::row("SELECT u.id, COALESCE(NULLIF(u.full_name, ''), u.username) AS name, u.pos_default_site_id, s.name AS site_name
                        FROM users u LEFT JOIN sites s ON s.id = u.pos_default_site_id WHERE u.id = :id", ['id' => (int)$m[1]]);
        if (!$u) {
            return null;
        }
        return ['id' => 0, 'name' => (string)$u['name'], 'rep_type' => 'cashier', 'user_id' => (int)$u['id'], 'user_name' => (string)$u['name'],
            'site_id' => $u['pos_default_site_id'] ? (int)$u['pos_default_site_id'] : null, 'site_name' => (string)($u['site_name'] ?? '')];
    }

    /** The rep with their user and the site they run: id, name, rep_type, user_id, user_name, site_id, site_name */
    public static function rep(int $id): ?array
    {
        $r = DB::row("SELECT r.id, r.name, r.rep_type, r.user_id, COALESCE(NULLIF(u.full_name, ''), u.username) AS user_name, u.pos_default_site_id
                        FROM sales_reps r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = :id", ['id' => $id]);
        if (!$r) {
            return null;
        }
        $site = DB::row('SELECT id, name FROM sites WHERE sales_rep_id = :r AND is_active = 1 ORDER BY id LIMIT 1', ['r' => $id]);
        if (!$site && $r['pos_default_site_id']) {
            $site = DB::row('SELECT id, name FROM sites WHERE id = :s', ['s' => (int)$r['pos_default_site_id']]);
        }
        $r['id'] = (int)$r['id'];
        $r['user_id'] = (int)($r['user_id'] ?? 0);
        $r['site_id'] = $site ? (int)$site['id'] : null;
        $r['site_name'] = $site ? (string)$site['name'] : '';
        return $r;
    }

    /** SQL: the transactions of the rep (t is the transactions table) */
    private static function whose(array $rep, array &$p): string
    {
        $parts = [];
        if ($rep['id']) {
            $p['dr_rep'] = $rep['id'];
            $parts[] = '(t.terminal_id IS NULL AND t.sales_rep_id = :dr_rep)';
        }
        if ($rep['user_id']) {
            $p['dr_u1'] = $rep['user_id'];
            $p['dr_u2'] = $rep['user_id'];
            $parts[] = '(t.terminal_id IS NOT NULL AND t.created_by = :dr_u1)';
            $parts[] = '(t.terminal_id IS NULL AND t.sales_rep_id IS NULL AND t.created_by = :dr_u2)';
        }
        $own = $parts ? '(' . implode(' OR ', $parts) . ')' : '1 = 0';
        [$sf, $sp] = Access::siteFilter('t.site_id', 'drs');
        $p += $sp;
        return $own . $sf;
    }

    /** The unit a line is shown in: [qty, unit]. The unit it was sold in, or the kilos of a crate sold by weight. */
    private static function unitOf(array $l): array
    {
        $q = (float)$l['qty'];
        $r = (float)$l['rate'];
        $uq = (float)($l['uom_qty'] ?? 0);
        $ur = (float)($l['uom_rate'] ?? 0);
        $unit = (string)($l['unit'] ?? '');
        $own = (string)($l['item_unit'] ?? '');
        if (abs($uq) > 0.000001 && $unit !== '' && abs($uq * $ur - $q * $r) < 0.01 + abs($q * $r) * 0.0001) {
            return [$uq, $unit];
        }
        return [$q, $own !== '' ? $own : $unit];
    }

    public static function unitText(string $unit, float $q): string
    {
        // crates and sacks (the units of a weight that varies) read as words: "2 crates", "1 sack"
        static $words = null;
        if ($words === null) {
            $words = [];
            try {
                foreach (DB::all('SELECT code, name FROM uom_units WHERE is_variable = 1') as $u) {
                    $words[strtoupper((string)$u['code'])] = Crates::wordOf((string)$u['name'], (string)$u['code']);
                }
            } catch (Throwable $e) {
                $words = [];
            }
            $words += ['CRT' => 'Crate'];
        }
        $one = $words[strtoupper($unit)] ?? null;
        if ($one !== null) {
            return strtolower(abs($q - 1) < 0.00001 ? $one : Crates::containerPlural($one));
        }
        return $unit;
    }

    /** Everything on the report of a rep for a date */
    public static function build(array $rep, string $date): array
    {
        $p = ['dd' => $date];
        $who = self::whose($rep, $p);
        $lines = DB::all("SELECT t.id AS txn_id, t.txn_type, t.customer_id, l.item_id, l.qty, l.rate, l.amount, l.tax_amount, l.unit, l.uom_qty, l.uom_rate,
                                 l.group_item_id, l.group_ref, l.group_qty, i.unit AS item_unit, i.item_type, c.name AS customer_name, pc.name AS parent_name,
                                 gi.unit AS group_unit
                            FROM transaction_lines l
                            JOIN transactions t ON t.id = l.txn_id
                            LEFT JOIN items i ON i.id = l.item_id
                            LEFT JOIN items gi ON gi.id = l.group_item_id
                            LEFT JOIN customers c ON c.id = t.customer_id
                            LEFT JOIN customers pc ON pc.id = c.parent_id
                           WHERE t.txn_type IN ('pos_sale', 'pos_return', 'sales_receipt', 'invoice') AND t.txn_date = :dd
                             AND t.is_voided = 0 AND t.is_pending = 0 AND t.status <> 'suspended'
                             AND COALESCE(i.item_type, '') NOT IN ('subtotal', 'payment')
                             AND $who
                           ORDER BY t.id, l.line_no", $p);
        $books = ['paid' => [], 'credit' => []];
        $groupSeen = [];
        $txns = [];
        foreach ($lines as $l) {
            $book = $l['txn_type'] === 'invoice' ? 'credit' : 'paid';
            $sgn = $l['txn_type'] === 'pos_return' ? -1 : 1;
            $txns[(int)$l['txn_id']] = true;
            $cid = (int)($l['customer_id'] ?? 0);
            $name = $cid ? ($l['parent_name'] ? $l['parent_name'] . ':' . $l['customer_name'] : (string)$l['customer_name']) : 'Walk-in customers';
            $amt = $sgn * ((float)$l['amount'] + (float)($l['tax_amount'] ?? 0));
            $gid = (int)($l['group_item_id'] ?? 0);
            $gref = (int)($l['group_ref'] ?? 0);
            if ($gid && $gref) {
                // an item group (a bundle) sold: the group, how many, at the amount of all its lines
                $unit = (string)($l['group_unit'] ?: 'pc');
                $gk = $l['txn_id'] . '|' . $gref;
                $q = isset($groupSeen[$gk]) ? 0.0 : $sgn * (float)$l['group_qty'];
                $groupSeen[$gk] = true;
            } else {
                [$q, $unit] = self::unitOf($l);
                $q *= $sgn;
                if ($unit === '') {
                    $unit = 'pc';
                }
            }
            $key = ($cid ? 'c' . $cid : 'w');
            $books[$book][$key]['name'] = $name;
            $books[$book][$key]['walkin'] = !$cid;
            $u = strtolower($unit);
            $books[$book][$key]['units'][$u]['unit'] = $unit;
            $books[$book][$key]['units'][$u]['qty'] = ($books[$book][$key]['units'][$u]['qty'] ?? 0) + $q;
            $books[$book][$key]['units'][$u]['amount'] = ($books[$book][$key]['units'][$u]['amount'] ?? 0) + $amt;
        }
        $out = ['rep' => $rep, 'date' => $date];
        foreach ($books as $book => $byCust) {
            uasort($byCust, fn($a, $b) => [$a['walkin'] ? 0 : 1, strtolower($a['name'])] <=> [$b['walkin'] ? 0 : 1, strtolower($b['name'])]);
            $rows = [];
            $total = 0.0;
            foreach ($byCust as $c) {
                $units = [];
                foreach ($c['units'] as $u) {
                    if (abs($u['qty']) < 0.00005 && abs($u['amount']) < 0.005) {
                        continue;            // sold and returned the same day
                    }
                    $units[] = ['qty' => round($u['qty'], 4), 'unit' => $u['unit'], 'amount' => r2($u['amount'])];
                    $total += $u['amount'];
                }
                if ($units) {
                    $rows[] = ['name' => $c['name'], 'units' => $units, 'amount' => r2(array_sum(array_column($units, 'amount')))];
                }
            }
            $out[$book] = $rows;
            $out[$book . '_total'] = r2($total);
        }

        // the collections: customers paying their accounts
        $p = ['dd' => $date];
        $who = self::whose($rep, $p);
        $coll = [];
        foreach (DB::all("SELECT t.id, t.customer_id, t.total, COALESCE(pm.name, 'Other') AS method, c.name AS customer_name, pc.name AS parent_name, pm.id AS pm_id
                            FROM transactions t
                            LEFT JOIN payment_methods pm ON pm.id = t.payment_method_id
                            LEFT JOIN customers c ON c.id = t.customer_id
                            LEFT JOIN customers pc ON pc.id = c.parent_id
                           WHERE t.txn_type = 'payment' AND t.txn_date = :dd AND t.is_voided = 0 AND t.is_pending = 0 AND $who
                           ORDER BY t.id", $p) as $r) {
            $txns[(int)$r['id']] = true;
            $name = $r['customer_id'] ? ($r['parent_name'] ? $r['parent_name'] . ':' . $r['customer_name'] : (string)$r['customer_name']) : 'No customer';
            $k = strtolower($name) . '|' . $r['method'];
            $coll[$k] ??= ['name' => $name, 'type' => (string)$r['method'], 'pm_id' => (int)$r['pm_id'], 'amount' => 0.0];
            $coll[$k]['amount'] += (float)$r['total'];
        }
        ksort($coll);
        $out['collections'] = array_values(array_map(fn($c) => ['amount' => r2($c['amount'])] + $c, $coll));
        $out['collections_total'] = r2(array_sum(array_column($out['collections'], 'amount')));

        // the cash summary: how the paid sales and the collections came in, by payment type
        $by = [];
        $p = ['dd' => $date];
        $who = self::whose($rep, $p);
        foreach (DB::all("SELECT pt.payment_method_id AS pm, SUM(CASE WHEN t.txn_type = 'pos_return' THEN -pt.amount ELSE pt.amount END) AS amt
                            FROM pos_tenders pt JOIN transactions t ON t.id = pt.txn_id
                           WHERE t.txn_type IN ('pos_sale', 'pos_return') AND t.txn_date = :dd AND t.is_voided = 0 AND t.is_pending = 0 AND t.status <> 'suspended' AND $who
                           GROUP BY pt.payment_method_id", $p) as $r) {
            $by[(int)$r['pm']]['sales'] = ($by[(int)$r['pm']]['sales'] ?? 0) + (float)$r['amt'];
        }
        $p = ['dd' => $date];
        $who = self::whose($rep, $p);
        foreach (DB::all("SELECT COALESCE(t.payment_method_id, 0) AS pm, SUM(t.total) AS amt FROM transactions t
                           WHERE t.txn_type = 'sales_receipt' AND t.txn_date = :dd AND t.is_voided = 0 AND t.is_pending = 0 AND $who
                           GROUP BY COALESCE(t.payment_method_id, 0)", $p) as $r) {
            $by[(int)$r['pm']]['sales'] = ($by[(int)$r['pm']]['sales'] ?? 0) + (float)$r['amt'];
        }
        foreach ($out['collections'] as $c) {
            $by[$c['pm_id']]['collection'] = ($by[$c['pm_id']]['collection'] ?? 0) + $c['amount'];
        }
        $methods = DB::all("SELECT id, name, method_type, is_active, show_in_pos FROM payment_methods
                             ORDER BY FIELD(method_type, 'cash', 'ewallet', 'bank_transfer', 'check', 'card', 'voucher', 'other'), name");
        $summary = [];
        foreach ($methods as $m) {
            $id = (int)$m['id'];
            $has = isset($by[$id]);
            if (!$has && (!(int)$m['is_active'] || !(int)$m['show_in_pos'])) {
                continue;
            }
            $s = r2($by[$id]['sales'] ?? 0);
            $c = r2($by[$id]['collection'] ?? 0);
            $summary[] = ['name' => (string)$m['name'], 'type' => (string)$m['method_type'], 'sales' => $s, 'collection' => $c, 'total' => r2($s + $c)];
            unset($by[$id]);
        }
        foreach ($by as $id => $b) {
            // a payment type no longer on the list, or none given
            $s = r2($b['sales'] ?? 0);
            $c = r2($b['collection'] ?? 0);
            $summary[] = ['name' => $id ? (string)DB::value('SELECT name FROM payment_methods WHERE id = :id', ['id' => $id]) : 'Other', 'type' => 'other', 'sales' => $s, 'collection' => $c, 'total' => r2($s + $c)];
        }
        $out['summary'] = $summary;
        $out['summary_total'] = [
            'sales' => r2(array_sum(array_column($summary, 'sales'))),
            'collection' => r2(array_sum(array_column($summary, 'collection'))),
            'total' => r2(array_sum(array_column($summary, 'total'))),
        ];
        $out['txn_count'] = count($txns);
        return $out;
    }
}
