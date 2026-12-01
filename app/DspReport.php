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
 *
 * v18: the report of one, two or all DSPs and sales representatives at once: the sales, collections and cash summary
 * of the people chosen together, each line naming whose it is, with a summary by DSP. The post-dated checks the DSPs
 * received that day are listed on their own (Post-Dated Checks): they are not payments yet, so they are not in the cash
 * summary (on its date a check is recorded as a payment, and counts then).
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

    /**
     * v18: the DSPs of a choice of values: a list ("5,u9,7", or an array of them) or "all"; only values of choices() are
     * kept, in the order of the choices. [value => pick()]
     */
    public static function picks($values, array $flat): array
    {
        if ($values === 'all') {
            $want = array_map('strval', array_keys($flat));      // (numeric keys come back as integers)
        } else {
            $want = is_array($values) ? $values : explode(',', (string)$values);
            $want = array_map(fn($v) => trim((string)$v), $want);
        }
        $out = [];
        foreach (array_keys($flat) as $v) {
            $v = (string)$v;
            if (in_array($v, $want, true) && ($r = self::pick($v))) {
                $out[$v] = $r + ['value' => $v];
            }
        }
        return $out;
    }

    /** SQL: the transactions of the reps (t is the transactions table); v18: one rep or several */
    private static function whose(array $reps, array &$p): string
    {
        if (isset($reps['id'])) {
            $reps = [$reps];
        }
        $parts = [];
        foreach (array_values($reps) as $i => $rep) {
            if ($rep['id']) {
                $p['dr_rep' . $i] = $rep['id'];
                $parts[] = '(t.terminal_id IS NULL AND t.sales_rep_id = :dr_rep' . $i . ')';
            }
            if ($rep['user_id']) {
                $p['dr_ua' . $i] = $rep['user_id'];
                $p['dr_ub' . $i] = $rep['user_id'];
                $parts[] = '(t.terminal_id IS NOT NULL AND t.created_by = :dr_ua' . $i . ')';
                $parts[] = '(t.terminal_id IS NULL AND t.sales_rep_id IS NULL AND t.created_by = :dr_ub' . $i . ')';
            }
        }
        $own = $parts ? '(' . implode(' OR ', $parts) . ')' : '1 = 0';
        [$sf, $sp] = Access::siteFilter('t.site_id', 'drs');
        $p += $sp;
        return $own . $sf;
    }

    /** v18: which of the reps a transaction is (the same rules as whose(), the first that fits); its key in $reps */
    private static function ownerOf(array $t, array $reps)
    {
        $term = !empty($t['terminal_id']);
        $rid = (int)($t['sales_rep_id'] ?? 0);
        $by = (int)($t['created_by'] ?? 0);
        foreach ($reps as $k => $rep) {
            if ((!$term && $rep['id'] && $rid === (int)$rep['id'])
                || ($rep['user_id'] && $by === (int)$rep['user_id'] && ($term || !$rid))) {
                return $k;
            }
        }
        return array_key_first($reps);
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

    /**
     * Everything on the report of a rep for a date. v18: of one rep or several ([value => pick()]): the lines of each
     * customer kept apart by rep when there are several ('who' names the rep), with 'by_rep' (the summary by rep) and
     * 'pdc' (the post-dated checks received).
     */
    public static function build(array $reps, string $date): array
    {
        if (isset($reps['id'])) {
            $reps = [(string)($reps['value'] ?? ($reps['id'] ?: 'u' . $reps['user_id'])) => $reps];
        }
        $many = count($reps) > 1;
        $rep = reset($reps);
        $byRep = [];
        foreach ($reps as $k => $r) {
            $byRep[$k] = ['name' => (string)$r['name'], 'paid' => 0.0, 'credit' => 0.0, 'collection' => 0.0, 'pdc' => 0.0, 'remit' => 0.0, 'txns' => 0];
        }
        $p = ['dd' => $date];
        $who = self::whose($reps, $p);
        $lines = DB::all("SELECT t.id AS txn_id, t.txn_type, t.customer_id, t.terminal_id, t.sales_rep_id, t.created_by, l.item_id, l.qty, l.rate, l.amount, l.tax_amount, l.unit, l.uom_qty, l.uom_rate,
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
        $txnOwner = [];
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
            $owner = self::ownerOf($l, $reps);
            if (!isset($txnOwner[(int)$l['txn_id']])) {
                $txnOwner[(int)$l['txn_id']] = $owner;
                $byRep[$owner]['txns']++;
            }
            $byRep[$owner][$book] += $amt;
            $key = ($cid ? 'c' . $cid : 'w') . ($many ? '@' . $owner : '');
            $books[$book][$key]['name'] = $name;
            $books[$book][$key]['who'] = $many ? (string)$reps[$owner]['name'] : '';
            $books[$book][$key]['walkin'] = !$cid;
            $u = strtolower($unit);
            $books[$book][$key]['units'][$u]['unit'] = $unit;
            $books[$book][$key]['units'][$u]['qty'] = ($books[$book][$key]['units'][$u]['qty'] ?? 0) + $q;
            $books[$book][$key]['units'][$u]['amount'] = ($books[$book][$key]['units'][$u]['amount'] ?? 0) + $amt;
        }
        $out = ['rep' => $rep, 'reps' => $reps, 'date' => $date];
        foreach ($books as $book => $byCust) {
            uasort($byCust, fn($a, $b) => [$a['walkin'] ? 0 : 1, strtolower($a['name']), strtolower($a['who'])] <=> [$b['walkin'] ? 0 : 1, strtolower($b['name']), strtolower($b['who'])]);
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
                    $rows[] = ['name' => $c['name'], 'who' => $c['who'], 'units' => $units, 'amount' => r2(array_sum(array_column($units, 'amount')))];
                }
            }
            $out[$book] = $rows;
            $out[$book . '_total'] = r2($total);
        }

        // the collections: customers paying their accounts
        $p = ['dd' => $date];
        $who = self::whose($reps, $p);
        $coll = [];
        foreach (DB::all("SELECT t.id, t.customer_id, t.total, t.terminal_id, t.sales_rep_id, t.created_by, COALESCE(pm.name, 'Other') AS method, c.name AS customer_name, pc.name AS parent_name, pm.id AS pm_id
                            FROM transactions t
                            LEFT JOIN payment_methods pm ON pm.id = t.payment_method_id
                            LEFT JOIN customers c ON c.id = t.customer_id
                            LEFT JOIN customers pc ON pc.id = c.parent_id
                           WHERE t.txn_type = 'payment' AND t.txn_date = :dd AND t.is_voided = 0 AND t.is_pending = 0 AND $who
                           ORDER BY t.id", $p) as $r) {
            $txns[(int)$r['id']] = true;
            $owner = self::ownerOf($r, $reps);
            $byRep[$owner]['txns']++;
            $byRep[$owner]['collection'] += (float)$r['total'];
            $name = $r['customer_id'] ? ($r['parent_name'] ? $r['parent_name'] . ':' . $r['customer_name'] : (string)$r['customer_name']) : 'No customer';
            $k = strtolower($name) . '|' . ($many ? strtolower((string)$reps[$owner]['name']) . '|' : '') . $r['method'];
            $coll[$k] ??= ['name' => $name, 'who' => $many ? (string)$reps[$owner]['name'] : '', 'type' => (string)$r['method'], 'pm_id' => (int)$r['pm_id'], 'amount' => 0.0];
            $coll[$k]['amount'] += (float)$r['total'];
        }
        ksort($coll);
        $out['collections'] = array_values(array_map(fn($c) => ['amount' => r2($c['amount'])] + $c, $coll));
        $out['collections_total'] = r2(array_sum(array_column($out['collections'], 'amount')));

        // the cash summary: how the paid sales and the collections came in, by payment type
        $by = [];
        $p = ['dd' => $date];
        $who = self::whose($reps, $p);
        foreach (DB::all("SELECT pt.payment_method_id AS pm, t.terminal_id, t.sales_rep_id, t.created_by,
                                 SUM(CASE WHEN t.txn_type = 'pos_return' THEN -pt.amount ELSE pt.amount END) AS amt
                            FROM pos_tenders pt JOIN transactions t ON t.id = pt.txn_id
                           WHERE t.txn_type IN ('pos_sale', 'pos_return') AND t.txn_date = :dd AND t.is_voided = 0 AND t.is_pending = 0 AND t.status <> 'suspended' AND $who
                           GROUP BY pt.payment_method_id, t.terminal_id, t.sales_rep_id, t.created_by", $p) as $r) {
            $by[(int)$r['pm']]['sales'] = ($by[(int)$r['pm']]['sales'] ?? 0) + (float)$r['amt'];
            $byRep[self::ownerOf($r, $reps)]['remit'] += (float)$r['amt'];
        }
        $p = ['dd' => $date];
        $who = self::whose($reps, $p);
        foreach (DB::all("SELECT COALESCE(t.payment_method_id, 0) AS pm, t.terminal_id, t.sales_rep_id, t.created_by, SUM(t.total) AS amt FROM transactions t
                           WHERE t.txn_type = 'sales_receipt' AND t.txn_date = :dd AND t.is_voided = 0 AND t.is_pending = 0 AND $who
                           GROUP BY COALESCE(t.payment_method_id, 0), t.terminal_id, t.sales_rep_id, t.created_by", $p) as $r) {
            $by[(int)$r['pm']]['sales'] = ($by[(int)$r['pm']]['sales'] ?? 0) + (float)$r['amt'];
            $byRep[self::ownerOf($r, $reps)]['remit'] += (float)$r['amt'];
        }
        foreach ($out['collections'] as $c) {
            $by[$c['pm_id']]['collection'] = ($by[$c['pm_id']]['collection'] ?? 0) + $c['amount'];
        }
        foreach ($byRep as $k => $b) {
            $byRep[$k]['remit'] += $b['collection'];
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

        // v18: the post-dated checks the DSPs received this day: listed, not in the cash summary (not payments yet)
        $out['pdc'] = self::pdc($reps, $date);
        $out['pdc_total'] = r2(array_sum(array_column($out['pdc'], 'amount')));
        foreach ($out['pdc'] as $c) {
            $byRep[$c['owner']]['pdc'] += (float)$c['amount'];
        }
        if ($many) {
            foreach ($out['pdc'] as &$c) {
                $c['who'] = (string)$reps[$c['owner']]['name'];
            }
            unset($c);
        }
        $out['by_rep'] = array_map(fn($b) => ['name' => $b['name'], 'paid' => r2($b['paid']), 'credit' => r2($b['credit']), 'collection' => r2($b['collection']),
            'pdc' => r2($b['pdc']), 'remit' => r2($b['remit']), 'txns' => $b['txns']], $byRep);
        return $out;
    }

    /**
     * v18: the post-dated checks (dated after the day they were received) the reps received on a date, at a POS counter or
     * on Receive Payments: by the reps' users. [customer, check (bank no., dated), check_date, amount, owner, status]
     */
    public static function pdc(array $reps, string $date): array
    {
        if (!Checks::ready()) {
            return [];
        }
        $users = [];
        foreach ($reps as $k => $r) {
            if (!empty($r['user_id']) && !isset($users[(int)$r['user_id']])) {
                $users[(int)$r['user_id']] = $k;
            }
        }
        if (!$users) {
            return [];
        }
        [$in, $p] = DB::in('dpu', array_keys($users));
        $p['dd'] = $date;
        [$sf, $sp] = Access::siteFilter('c.site_id', 'dps');
        $p += $sp;
        $out = [];
        foreach (DB::all("SELECT c.*, cu.name AS customer_name, pc.name AS parent_name FROM customer_checks c
                            JOIN customers cu ON cu.id = c.customer_id LEFT JOIN customers pc ON pc.id = cu.parent_id
                            LEFT JOIN transactions t ON t.id = c.payment_txn_id
                           WHERE c.received_date = :dd AND c.check_date > c.received_date AND c.created_by IN $in
                             AND (c.payment_txn_id IS NULL OR t.is_voided = 0)$sf
                           ORDER BY cu.name, c.check_date, c.id", $p) as $c) {
            $out[] = [
                'id' => (int)$c['id'], 'name' => $c['parent_name'] ? $c['parent_name'] . ':' . $c['customer_name'] : (string)$c['customer_name'],
                'check' => Checks::describe($c), 'bank' => (string)$c['bank'], 'check_no' => (string)$c['check_no'], 'check_date' => (string)$c['check_date'],
                'amount' => r2((float)$c['amount']), 'owner' => $users[(int)$c['created_by']], 'who' => '', 'status' => Checks::statusText(Checks::status($c)),
                'ack' => Checks::ackNo((int)$c['id']),
            ];
        }
        return $out;
    }
}
