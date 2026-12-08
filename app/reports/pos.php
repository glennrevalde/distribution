<?php
declare(strict_types=1);

/** Point of Sale operational reports. */

function pos_tender_type(string $t): string
{
    return ['cash' => 'Cash', 'check' => 'Check', 'card' => 'Card', 'ewallet' => 'E-wallet', 'bank_transfer' => 'Bank transfer', 'voucher' => 'Gift voucher', 'other' => 'Other'][$t] ?? $t;
}

/** What the POS reports ask the sales lines for: the counter, site, cashier and the item filters */
function pos_line_opt(array $f): array
{
    return ['pos_only' => true, 'terminal_id' => $f['terminal_id'], 'site_id' => $f['site_id'], 'created_by' => $f['user_id'] ?? null,
        'item_id' => $f['item_id'] ?? null, 'category_id' => $f['category_id'] ?? null, 'item_type' => $f['item_type'] ?? '', 'pref_vendor_id' => $f['pref_vendor_id'] ?? null];
}

function pos_group(array $f, callable $keyFn, string $label, ?callable $refFn = null): array
{
    $lines = Report::salesLines($f['from'], $f['to'], pos_line_opt($f));
    $by = [];
    foreach ($lines as $l) {
        $k = $keyFn($l);
        $by[$k]['qty'] = ($by[$k]['qty'] ?? 0) + $l['s_qty'];
        $by[$k]['amount'] = ($by[$k]['amount'] ?? 0) + $l['s_amount'];
        $by[$k]['disc'] = ($by[$k]['disc'] ?? 0) + ($l['sgn'] > 0 ? (float)$l['discount_amount'] : 0);
        $by[$k]['cost'] = ($by[$k]['cost'] ?? 0) + $l['s_cost'];
        $by[$k]['txns'][$l['txn_id']] = true;
        if ($refFn) {
            $by[$k]['_ref'] = $refFn($l);
        }
    }
    ksort($by);
    $rows = [];
    $tot = ['name' => 'TOTAL', 'qty' => 0.0, 'amount' => 0.0, 'disc' => 0.0, 'cost' => 0.0];
    foreach ($by as $k => $b) {
        $rows[] = ['name' => $k, 'count' => count($b['txns']), 'qty' => $b['qty'], 'disc' => r2($b['disc']), 'amount' => r2($b['amount']), 'cost' => r2($b['cost']), 'margin' => r2($b['amount'] - $b['cost']),
            '_ref' => $b['_ref'] ?? []];
        foreach (['qty', 'amount', 'disc', 'cost'] as $x) {
            $tot[$x] += $b[$x];
        }
    }
    $tot['margin'] = r2($tot['amount'] - $tot['cost']);
    return [
        'columns' => [['key' => 'name', 'label' => $label], ['key' => 'count', 'label' => 'Receipts', 'type' => 'int'], ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'],
            ['key' => 'disc', 'label' => 'Discounts', 'type' => 'money'], ['key' => 'amount', 'label' => 'Net sales', 'type' => 'money'],
            ['key' => 'cost', 'label' => 'Cost', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'margin', 'label' => 'Margin', 'type' => 'money', 'sensitive' => 'cost']],
        'rows' => $rows, 'totals' => $tot, 'notes' => 'Counter sales less returns, net of VAT.',
    ];
}

Report::define('pos_sales_item', [
    'filters' => ['range', 'terminal', 'site', 'cashier', 'item', 'category', 'item_type', 'pref_vendor'],
    'default_dates' => 'today',
    'run' => fn(array $f) => pos_group($f, fn($l) => $l['item_code'] ? $l['item_code'] . ' - ' . $l['item_name'] : $l['item_label'], 'Item', fn($l) => ['item' => (int)$l['item_id']]),
]);

Report::define('pos_sales_category', [
    'filters' => ['range', 'terminal', 'site', 'cashier', 'category', 'item_type', 'pref_vendor'],
    'default_dates' => 'today',
    'run' => function (array $f): array {
        $cats = DB::pairs('SELECT id, name FROM item_categories');
        return pos_group($f, fn($l) => $cats[$l['category_id']] ?? '(uncategorized)', 'Category');
    },
]);

Report::define('pos_sales_cashier', [
    'filters' => ['range', 'terminal', 'site', 'cashier'],
    'default_dates' => 'today',
    'sortable' => false,
    'run' => function (array $f): array {
        // one group per cashier: the sales figures on the cashier's line, then how the money came in,
        // one line per payment method (the two earlier reports, by cashier and by payment method, in one)
        $users = DB::pairs('SELECT id, full_name FROM users');
        $lines = Report::salesLines($f['from'], $f['to'], pos_line_opt($f));
        $by = [];
        foreach ($lines as $l) {
            $k = (int)$l['created_by'];
            $by[$k]['qty'] = ($by[$k]['qty'] ?? 0) + $l['s_qty'];
            $by[$k]['amount'] = ($by[$k]['amount'] ?? 0) + $l['s_amount'];
            $by[$k]['disc'] = ($by[$k]['disc'] ?? 0) + ($l['sgn'] > 0 ? (float)$l['discount_amount'] : 0);
            $by[$k]['cost'] = ($by[$k]['cost'] ?? 0) + $l['s_cost'];
            $by[$k]['txns'][$l['txn_id']] = true;
        }
        $p = ['f' => $f['from'], 't' => $f['to']];
        $and = '';
        if ($f['terminal_id']) {
            $and .= ' AND t.terminal_id = :term';
            $p['term'] = $f['terminal_id'];
        }
        if ($f['site_id']) {
            $and .= ' AND t.site_id = :site';
            $p['site'] = $f['site_id'];
        }
        if ($f['user_id']) {
            $and .= ' AND t.created_by = :cashier';
            $p['cashier'] = $f['user_id'];
        }
        $voids = DB::pairs("SELECT t.created_by, COUNT(*) FROM transactions t WHERE t.txn_type = 'pos_sale' AND t.is_voided = 1 AND t.txn_date BETWEEN :f AND :t $and GROUP BY t.created_by", $p);
        $tenders = DB::all("SELECT t.created_by, pm.name, pm.method_type, SUM(CASE WHEN t.txn_type = 'pos_return' THEN -pt.amount ELSE pt.amount END) AS amt, COUNT(DISTINCT t.id) AS cnt
                              FROM pos_tenders pt JOIN transactions t ON t.id = pt.txn_id JOIN payment_methods pm ON pm.id = pt.payment_method_id
                             WHERE t.is_voided = 0 AND t.status <> 'suspended' AND t.txn_date BETWEEN :f AND :t $and
                             GROUP BY t.created_by, pm.name, pm.method_type ORDER BY pm.name", $p);
        $charges = DB::all("SELECT t.created_by, COUNT(*) AS c, COALESCE(SUM(t.total),0) AS s FROM transactions t
                             WHERE t.txn_type = 'invoice' AND t.terminal_id IS NOT NULL AND t.is_voided = 0 AND t.txn_date BETWEEN :f AND :t $and GROUP BY t.created_by", $p);
        $pay = [];
        foreach ($tenders as $r) {
            $pay[(int)$r['created_by']][] = ['name' => $r['name'], 'type' => pos_tender_type((string)$r['method_type']), 'count' => (int)$r['cnt'], 'tendered' => r2($r['amt'])];
            $by[(int)$r['created_by']] ??= ['qty' => 0, 'amount' => 0, 'disc' => 0, 'cost' => 0, 'txns' => []];
        }
        foreach ($charges as $r) {
            $pay[(int)$r['created_by']][] = ['name' => 'Charged to customer accounts', 'type' => 'On account', 'count' => (int)$r['c'], 'tendered' => r2($r['s'])];
            $by[(int)$r['created_by']] ??= ['qty' => 0, 'amount' => 0, 'disc' => 0, 'cost' => 0, 'txns' => []];
        }
        // v9: customers paying an account balance at the counter (by payment type), and the post-dated checks received
        // (Receipt of Post Dated Check, with their details): shown under each cashier, not in the tendered sales
        $extra = [];
        foreach (DB::all("SELECT t.created_by, COALESCE(pm.name, '(no payment type)') AS name, COUNT(*) AS c, SUM(t.total) AS s FROM transactions t
                            LEFT JOIN payment_methods pm ON pm.id = t.payment_method_id
                           WHERE t.txn_type = 'payment' AND t.terminal_id IS NOT NULL AND t.is_voided = 0 AND t.txn_date BETWEEN :f AND :t $and
                           GROUP BY t.created_by, pm.name ORDER BY pm.name", $p) as $r) {
            $extra[(int)$r['created_by']][] = ['name' => $r['name'], 'type' => 'Account payment', 'count' => (int)$r['c'], 'tendered' => r2($r['s']), '_class' => 'indent-1'];
            $by[(int)$r['created_by']] ??= ['qty' => 0, 'amount' => 0, 'disc' => 0, 'cost' => 0, 'txns' => []];
        }
        $pdcList = array_values(array_filter(Checks::pdcReceived(['from' => $f['from'], 'to' => $f['to'], 'user_id' => $f['user_id'] ?? null,
            'terminal_id' => $f['terminal_id'] ?? null, 'site_id' => $f['site_id'] ?? null]), fn($c) => $c['source'] === 'pos'));
        foreach ($pdcList as $c) {
            $uid = (int)$c['created_by'];
            $by[$uid] ??= ['qty' => 0, 'amount' => 0, 'disc' => 0, 'cost' => 0, 'txns' => []];
            if (!isset($extra[$uid]['pdc'])) {
                $extra[$uid]['pdc'] = ['name' => 'Receipt of Post Dated Check', 'type' => 'Not yet paid', 'count' => 0, 'tendered' => 0.0, '_class' => 'indent-1'];
            }
            $extra[$uid]['pdc']['count']++;
            $extra[$uid]['pdc']['tendered'] = r2($extra[$uid]['pdc']['tendered'] + (float)$c['amount']);
            $extra[$uid]['pdc_rows'][] = ['name' => $c['customer_name'] . ': ' . $c['bank'] . ' no. ' . $c['check_no'] . ', dated ' . fdate($c['check_date']),
                'type' => 'Post-dated check', 'tendered' => r2((float)$c['amount']), '_class' => 'indent-2'];
        }
        uksort($by, fn($a, $b) => strcmp($users[$a] ?? '?', $users[$b] ?? '?'));
        $rows = [];
        $tot = ['name' => 'TOTAL', 'count' => 0, 'qty' => 0.0, 'disc' => 0.0, 'amount' => 0.0, 'cost' => 0.0, 'margin' => 0.0, 'voids' => 0, 'tendered' => 0.0];
        $byMethod = [];
        foreach ($by as $uid => $b) {
            $tendered = array_sum(array_column($pay[$uid] ?? [], 'tendered'));
            $rows[] = ['name' => $users[$uid] ?? 'Cashier #' . $uid, 'count' => count($b['txns']), 'qty' => $b['qty'], 'disc' => r2($b['disc']), 'amount' => r2($b['amount']),
                'cost' => r2($b['cost']), 'margin' => r2($b['amount'] - $b['cost']), 'voids' => (int)($voids[$uid] ?? 0), 'tendered' => r2($tendered), '_class' => 'group-row'];
            foreach ($pay[$uid] ?? [] as $m) {
                $rows[] = ['name' => $m['name'], 'type' => $m['type'], 'count' => $m['count'], 'tendered' => $m['tendered'], '_class' => 'indent-1'];
                $byMethod[$m['name']]['count'] = ($byMethod[$m['name']]['count'] ?? 0) + $m['count'];
                $byMethod[$m['name']]['tendered'] = ($byMethod[$m['name']]['tendered'] ?? 0) + $m['tendered'];
                $byMethod[$m['name']]['type'] = $m['type'];
            }
            foreach ($extra[$uid] ?? [] as $k => $x) {
                if ($k !== 'pdc' && $k !== 'pdc_rows') {
                    $rows[] = $x;
                }
            }
            if (isset($extra[$uid]['pdc'])) {
                $rows[] = $extra[$uid]['pdc'];
                foreach ($extra[$uid]['pdc_rows'] as $x) {
                    $rows[] = $x;
                }
            }
            $tot['count'] += count($b['txns']);
            $tot['qty'] += $b['qty'];
            $tot['disc'] += $b['disc'];
            $tot['amount'] += $b['amount'];
            $tot['cost'] += $b['cost'];
            $tot['voids'] += (int)($voids[$uid] ?? 0);
            $tot['tendered'] += $tendered;
        }
        if (count($by) > 1 && $byMethod) {
            // every cashier together, by payment method
            $rows[] = ['name' => 'All cashiers, by payment method', '_class' => 'group-row'];
            ksort($byMethod);
            foreach ($byMethod as $name => $m) {
                $rows[] = ['name' => $name, 'type' => $m['type'], 'count' => $m['count'], 'tendered' => r2($m['tendered']), '_class' => 'indent-1'];
            }
        }
        $tot['margin'] = r2($tot['amount'] - $tot['cost']);
        foreach (['disc', 'amount', 'cost', 'tendered'] as $x) {
            $tot[$x] = r2($tot[$x]);
        }
        return [
            'grouped' => true,
            'columns' => [
                ['key' => 'name', 'label' => 'Cashier / payment method'], ['key' => 'type', 'label' => 'Type'],
                ['key' => 'count', 'label' => 'Receipts', 'type' => 'int'], ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'],
                ['key' => 'disc', 'label' => 'Discounts', 'type' => 'money'], ['key' => 'amount', 'label' => 'Net sales (ex VAT)', 'type' => 'money'],
                ['key' => 'cost', 'label' => 'Cost', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'margin', 'label' => 'Margin', 'type' => 'money', 'sensitive' => 'cost'],
                ['key' => 'voids', 'label' => 'Voids', 'type' => 'int'], ['key' => 'tendered', 'label' => 'Tendered (incl. VAT)', 'type' => 'money'],
            ],
            'rows' => $rows, 'totals' => $tot,
            'notes' => 'Each cashier\'s line is their counter sales less returns, net of VAT, with the number of receipts and voids. The lines under it show how the money came in, by payment method, VAT included; "Charged to customer accounts" is the sales put on account at the counter. '
                . 'Account payments are customers paying a balance at the counter, by payment type; Receipt of Post Dated Check lists the post-dated checks received, with their details. Neither is in the tendered total of the sales.',
        ];
    },
]);

Report::define('pos_sales_payment', [
    'filters' => ['range', 'terminal', 'cashier'],
    'default_dates' => 'today',
    'run' => function (array $f): array {
        $sql = "SELECT pm.name, pm.method_type, SUM(CASE WHEN t.txn_type = 'pos_return' THEN -pt.amount ELSE pt.amount END) AS amt, COUNT(DISTINCT t.id) AS cnt
                  FROM pos_tenders pt JOIN transactions t ON t.id = pt.txn_id JOIN payment_methods pm ON pm.id = pt.payment_method_id
                 WHERE t.is_voided = 0 AND t.status <> 'suspended' AND t.txn_date BETWEEN :f AND :t";
        $p = ['f' => $f['from'], 't' => $f['to']];
        if ($f['terminal_id']) {
            $sql .= ' AND t.terminal_id = :term';
            $p['term'] = $f['terminal_id'];
        }
        if ($f['user_id']) {
            $sql .= ' AND t.created_by = :cashier';
            $p['cashier'] = $f['user_id'];
        }
        $rows = [];
        $tot = 0.0;
        foreach (DB::all($sql . ' GROUP BY pm.name, pm.method_type ORDER BY pm.name', $p) as $r) {
            $rows[] = ['name' => $r['name'], 'type' => $r['method_type'], 'count' => (int)$r['cnt'], 'amount' => r2($r['amt'])];
            $tot += $r['amt'];
        }
        $charge = DB::row("SELECT COUNT(*) AS c, COALESCE(SUM(total),0) AS s FROM transactions WHERE txn_type = 'invoice' AND terminal_id IS NOT NULL AND is_voided = 0 AND txn_date BETWEEN :f AND :t"
            . ($f['terminal_id'] ? ' AND terminal_id = :term' : '')
            . ($f['user_id'] ? ' AND created_by = :cashier' : ''), $p);
        if ((int)$charge['c']) {
            $rows[] = ['name' => 'Charged to customer accounts', 'type' => 'account', 'count' => (int)$charge['c'], 'amount' => r2($charge['s'])];
            $tot += $charge['s'];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Payment method'], ['key' => 'type', 'label' => 'Type'], ['key' => 'count', 'label' => 'Transactions', 'type' => 'int'], ['key' => 'amount', 'label' => 'Amount (incl. VAT)', 'type' => 'money']],
            'rows' => $rows, 'totals' => ['name' => 'TOTAL', 'amount' => r2($tot)]];
    },
]);

Report::define('pos_sales_hour', [
    'filters' => ['range', 'terminal', 'site', 'cashier'],
    'default_dates' => 'this_month',
    'sortable' => false,
    'run' => function (array $f): array {
        $sql = "SELECT HOUR(t.created_at) AS hr, COUNT(*) AS cnt, SUM(CASE WHEN t.txn_type = 'pos_return' THEN -t.subtotal ELSE t.subtotal END) AS net
                  FROM transactions t WHERE t.txn_type IN ('pos_sale','pos_return') AND t.is_voided = 0 AND t.status <> 'suspended' AND t.txn_date BETWEEN :f AND :t";
        $p = ['f' => $f['from'], 't' => $f['to']];
        if ($f['terminal_id']) {
            $sql .= ' AND t.terminal_id = :term';
            $p['term'] = $f['terminal_id'];
        }
        if ($f['user_id']) {
            $sql .= ' AND t.created_by = :cashier';
            $p['cashier'] = $f['user_id'];
        }
        if ($f['site_id']) {
            $sql .= ' AND t.site_id = :s';
            $p['s'] = $f['site_id'];
        }
        $data = DB::all($sql . ' GROUP BY HOUR(t.created_at) ORDER BY hr', $p);
        $bars = [];
        $rows = [];
        $tot = 0.0;
        $cnt = 0;
        foreach ($data as $d) {
            $label = sprintf('%02d:00–%02d:59', $d['hr'], $d['hr']);
            $bars[$label] = r2($d['net']);
            $rows[] = ['hour' => $label, 'count' => (int)$d['cnt'], 'amount' => r2($d['net']), 'avg' => $d['cnt'] ? r2($d['net'] / $d['cnt']) : 0];
            $tot += $d['net'];
            $cnt += (int)$d['cnt'];
        }
        // v33: the total of the Transactions column too, and the average sale of all of them
        return ['chart' => ['bars' => $bars, 'bars_title' => 'Net sales by hour'],
            'columns' => [['key' => 'hour', 'label' => 'Hour'], ['key' => 'count', 'label' => 'Transactions', 'type' => 'int'], ['key' => 'amount', 'label' => 'Net sales', 'type' => 'money'], ['key' => 'avg', 'label' => 'Average sale', 'type' => 'money']],
            'rows' => $rows, 'totals' => ['hour' => 'TOTAL', 'count' => $cnt, 'amount' => r2($tot), 'avg' => $cnt ? r2($tot / $cnt) : 0]];
    },
]);

Report::define('pos_daily_summary', [
    'filters' => ['range', 'terminal', 'cashier', 'class'],
    'default_dates' => 'this_month',
    'sortable' => false,
    'run' => function (array $f): array {
        $sql = "SELECT t.txn_date, pt.name AS terminal, t.txn_type, t.is_voided, COUNT(*) AS cnt, SUM(t.subtotal) AS sub, SUM(t.tax_total) AS tax, SUM(t.total) AS total
                  FROM transactions t JOIN pos_terminals pt ON pt.id = t.terminal_id
                 WHERE t.txn_type IN ('pos_sale','pos_return') AND t.status <> 'suspended' AND t.txn_date BETWEEN :f AND :t";
        $p = ['f' => $f['from'], 't' => $f['to']];
        if ($f['terminal_id']) {
            $sql .= ' AND t.terminal_id = :term';
            $p['term'] = $f['terminal_id'];
        }
        if ($f['user_id']) {
            $sql .= ' AND t.created_by = :cashier';
            $p['cashier'] = $f['user_id'];
        }
        // the class of the sale (the terminal's or the one the cashier chose); "Unclassified" = sales without one
        [$csql, $cp] = Classes::sqlFilter($f['class_id'] ? (int)$f['class_id'] : null, 't', 'dclass');
        $sql .= $csql;
        $p += $cp;
        $by = [];
        foreach (DB::all($sql . ' GROUP BY t.txn_date, pt.name, t.txn_type, t.is_voided ORDER BY t.txn_date, pt.name', $p) as $r) {
            $k = $r['txn_date'] . '|' . $r['terminal'];
            $by[$k] = ($by[$k] ?? ['date' => $r['txn_date'], 'terminal' => $r['terminal'], 'count' => 0, 'net' => 0.0, 'returns' => 0.0, 'voids' => 0.0, 'tax' => 0.0, 'total' => 0.0]);
            if ((int)$r['is_voided']) {
                $by[$k]['voids'] += $r['total'];
            } elseif ($r['txn_type'] === 'pos_return') {
                $by[$k]['returns'] += $r['total'];
                $by[$k]['net'] -= $r['sub'];
                $by[$k]['tax'] -= $r['tax'];
                $by[$k]['total'] -= $r['total'];
            } else {
                $by[$k]['count'] += $r['cnt'];
                $by[$k]['net'] += $r['sub'];
                $by[$k]['tax'] += $r['tax'];
                $by[$k]['total'] += $r['total'];
            }
        }
        $rows = array_values($by);
        $tot = ['date' => 'TOTAL'];
        foreach (['count', 'net', 'returns', 'voids', 'tax', 'total'] as $x) {
            $tot[$x] = array_sum(array_column($rows, $x));
        }
        return ['columns' => [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'terminal', 'label' => 'Terminal'], ['key' => 'count', 'label' => 'Sales', 'type' => 'int'],
            ['key' => 'returns', 'label' => 'Returns', 'type' => 'money'], ['key' => 'voids', 'label' => 'Voids', 'type' => 'money'], ['key' => 'net', 'label' => 'Net sales', 'type' => 'money'],
            ['key' => 'tax', 'label' => 'VAT', 'type' => 'money'], ['key' => 'total', 'label' => 'Total', 'type' => 'money']], 'rows' => $rows, 'totals' => $tot];
    },
]);

Report::define('pos_readings', [
    'filters' => ['range', 'terminal'],
    'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $sql = 'SELECT r.*, t.name AS terminal, u.username FROM pos_readings r JOIN pos_terminals t ON t.id = r.terminal_id JOIN users u ON u.id = r.created_by WHERE r.business_date BETWEEN :f AND :t';
        $p = ['f' => $f['from'], 't' => $f['to']];
        if ($f['terminal_id']) {
            $sql .= ' AND r.terminal_id = :term';
            $p['term'] = $f['terminal_id'];
        }
        $rows = array_map(fn($r) => [
            'date' => $r['business_date'], 'type' => $r['reading_type'] . ($r['z_no'] ? ' #' . $r['z_no'] : ''), 'terminal' => $r['terminal'], 'receipts' => trim($r['first_receipt'] . ' – ' . $r['last_receipt'], ' –'),
            'gross' => (float)$r['gross_sales'], 'disc' => (float)$r['discounts'], 'returns' => (float)$r['returns'], 'voids' => (float)$r['voids'], 'net' => (float)$r['net_sales'], 'tax' => (float)$r['tax'],
            'expected' => (float)$r['expected_cash'], 'counted' => $r['counted_cash'] !== null ? (float)$r['counted_cash'] : '', 'overshort' => $r['over_short'] !== null ? (float)$r['over_short'] : '', 'by' => $r['username'],
            '_links' => ['type' => Report::link('pos.shifts', ['a' => 'reading', 'id' => $r['id']])],
        ], DB::all($sql . ' ORDER BY r.business_date, r.id', $p));
        return ['columns' => [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'type', 'label' => 'Reading'], ['key' => 'terminal', 'label' => 'Terminal'], ['key' => 'receipts', 'label' => 'Receipts'],
            ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'], ['key' => 'disc', 'label' => 'Discounts', 'type' => 'money'], ['key' => 'returns', 'label' => 'Returns', 'type' => 'money'],
            ['key' => 'voids', 'label' => 'Voids', 'type' => 'money'], ['key' => 'net', 'label' => 'Net', 'type' => 'money'], ['key' => 'tax', 'label' => 'VAT', 'type' => 'money'],
            ['key' => 'expected', 'label' => 'Expected cash', 'type' => 'money'], ['key' => 'counted', 'label' => 'Counted', 'type' => 'money'], ['key' => 'overshort', 'label' => 'Over/(short)', 'type' => 'money'],
            ['key' => 'by', 'label' => 'By']], 'rows' => $rows];
    },
]);

Report::define('pos_discount_log', [
    'filters' => ['range', 'terminal', 'user'],
    'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $sql = "SELECT t.id AS txn_id, t.txn_type, t.txn_no, t.receipt_no, t.created_at, t.approved_by, pt.name AS terminal, u.full_name, i.code, l.qty, l.rate, l.discount_pct, l.discount_amount
                  FROM transaction_lines l JOIN transactions t ON t.id = l.txn_id JOIN users u ON u.id = t.created_by
                  LEFT JOIN pos_terminals pt ON pt.id = t.terminal_id LEFT JOIN items i ON i.id = l.item_id
                 WHERE t.terminal_id IS NOT NULL AND t.txn_type IN ('pos_sale','invoice') AND t.status <> 'suspended' AND l.discount_amount > 0 AND t.txn_date BETWEEN :f AND :t";
        $p = ['f' => $f['from'], 't' => $f['to']];
        if ($f['terminal_id']) {
            $sql .= ' AND t.terminal_id = :term';
            $p['term'] = $f['terminal_id'];
        }
        if ($f['user_id']) {
            $sql .= ' AND t.created_by = :u';
            $p['u'] = $f['user_id'];
        }
        $users = DB::pairs('SELECT id, username FROM users');
        $rows = [];
        $tot = 0.0;
        foreach (DB::all($sql . ' ORDER BY t.created_at', $p) as $r) {
            $rows[] = ['time' => $r['created_at'], 'receipt' => $r['receipt_no'] ?: $r['txn_no'], 'terminal' => $r['terminal'], 'cashier' => $r['full_name'], 'item' => $r['code'],
                'qty' => (float)$r['qty'], 'price' => (float)$r['rate'], 'pct' => (float)$r['discount_pct'], 'amount' => (float)$r['discount_amount'],
                'approved' => $r['approved_by'] ? ($users[$r['approved_by']] ?? '') : '', '_links' => ['receipt' => Report::txnLink($r)]];
            $tot += $r['discount_amount'];
        }
        return ['columns' => [['key' => 'time', 'label' => 'Time', 'type' => 'datetime'], ['key' => 'receipt', 'label' => 'Receipt'], ['key' => 'terminal', 'label' => 'Terminal'],
            ['key' => 'cashier', 'label' => 'Cashier'], ['key' => 'item', 'label' => 'Item'], ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'], ['key' => 'price', 'label' => 'Price', 'type' => 'money'],
            ['key' => 'pct', 'label' => 'Disc %', 'type' => 'pct'], ['key' => 'amount', 'label' => 'Discount', 'type' => 'money'], ['key' => 'approved', 'label' => 'Approved by']],
            'rows' => $rows, 'totals' => ['time' => 'TOTAL', 'amount' => r2($tot)]];
    },
]);

Report::define('pos_void_log', [
    'filters' => ['range', 'terminal', 'user'],
    'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $sql = "SELECT a.*, t.name AS terminal FROM audit_trail a LEFT JOIN pos_terminals t ON t.id = a.terminal_id
                 WHERE a.module = 'pos' AND a.action IN ('void','delete','refund') AND a.created_at BETWEEN :f AND :t";
        $p = ['f' => $f['from'] . ' 00:00:00', 't' => $f['to'] . ' 23:59:59'];
        if ($f['terminal_id']) {
            $sql .= ' AND a.terminal_id = :term';
            $p['term'] = $f['terminal_id'];
        }
        if ($f['user_id']) {
            $sql .= ' AND a.user_id = :u';
            $p['u'] = $f['user_id'];
        }
        $rows = [];
        $tot = 0.0;
        foreach (DB::all($sql . ' ORDER BY a.id', $p) as $a) {
            $t = $a['record_id'] ? Txn::load((int)$a['record_id']) : null;
            $rows[] = ['time' => $a['created_at'], 'action' => ucfirst($a['action']), 'record' => $a['record_ref'], 'terminal' => $a['terminal'], 'user' => $a['username'],
                'amount' => (float)$a['amount'], 'reason' => $a['reason'], 'approved' => $a['approved_by'],
                '_links' => ['record' => $t ? Report::txnLink(['txn_type' => $t['txn_type'], 'txn_id' => $t['id']]) : null]];
            $tot += (float)$a['amount'];
        }
        return ['columns' => [['key' => 'time', 'label' => 'Time', 'type' => 'datetime'], ['key' => 'action', 'label' => 'Action'], ['key' => 'record', 'label' => 'Receipt'],
            ['key' => 'terminal', 'label' => 'Terminal'], ['key' => 'user', 'label' => 'Cashier'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ['key' => 'reason', 'label' => 'Reason'], ['key' => 'approved', 'label' => 'Approved by']],
            'rows' => $rows, 'totals' => ['time' => 'TOTAL', 'amount' => r2($tot)],
            'notes' => 'Taken from the audit trail. Every void and refund requires a supervisor.'];
    },
]);

/**
 * v21: the payment types of POS sales, with how much each took, in the order they were taken:
 * txn id => [payment type name => amount]. A type taken twice (two GCash references) is added up.
 */
function pos_tenders_of(array $txnIds): array
{
    $out = [];
    if (!$txnIds) {
        return $out;
    }
    [$in, $p] = DB::in('ptn', array_values(array_unique(array_map('intval', $txnIds))));
    foreach (DB::all("SELECT pv.txn_id, pm.name, pv.amount FROM pos_tenders pv JOIN payment_methods pm ON pm.id = pv.payment_method_id
                       WHERE pv.txn_id IN $in ORDER BY pv.txn_id, pv.id", $p) as $r) {
        $t = (int)$r['txn_id'];
        $n = (string)$r['name'];
        $out[$t][$n] = r2(($out[$t][$n] ?? 0) + (float)$r['amount']);
    }
    return $out;
}

/**
 * v21: a Payment Mode as the POS reports show it. Paid one way: its name ("Cash"). Paid more than one way: each
 * payment type with its amount, in the order taken ("GCash: 1,500.00, Cash: 1,000.00"). $suffix: " refund" on a return.
 */
function pos_pay_mode(array $tenders, string $suffix = ''): string
{
    if (count($tenders) <= 1) {
        return $tenders ? array_key_first($tenders) . $suffix : '';
    }
    $parts = [];
    foreach ($tenders as $name => $amt) {
        $parts[] = $name . $suffix . ': ' . money((float)$amt);
    }
    return implode(', ', $parts);
}

/**
 * POS Sales by Transaction No. (detail) — every receipt with the items sold on it.
 * One heading row per transaction number, then one row per item, then the receipt totals.
 */
Report::define('pos_sales_txn', [
    'filters' => ['range', 'terminal', 'site', 'cashier'],
    'default_dates' => 'today',
    'sortable' => false,
    'run' => function (array $f): array {
        $lines = Report::salesLines($f['from'], $f['to'], ['pos_only' => true, 'terminal_id' => $f['terminal_id'],
            'site_id' => $f['site_id'], 'created_by' => $f['user_id'] ?? null]);
        $byTxn = [];
        foreach ($lines as $l) {
            $byTxn[(int)$l['txn_id']][] = $l;
        }
        $rows = [];
        $tot = ['ref' => 'TOTAL', 'qty' => 0.0, 'disc' => 0.0, 'amount' => 0.0, 'tax' => 0.0, 'total' => 0.0, 'cost' => 0.0, 'margin' => 0.0];
        if ($byTxn) {
            [$in, $p] = DB::in('t', array_keys($byTxn));
            $heads = DB::all("SELECT t.id, t.txn_type, t.txn_no, t.receipt_no, t.txn_date, t.created_at, t.subtotal, t.tax_total, t.total, t.is_voided,
                                     COALESCE(NULLIF(u.full_name, ''), u.username) AS cashier, pt.name AS terminal, c.name AS customer
                                FROM transactions t
                                JOIN users u ON u.id = t.created_by
                                LEFT JOIN pos_terminals pt ON pt.id = t.terminal_id
                                LEFT JOIN customers c ON c.id = t.customer_id
                               WHERE t.id IN $in ORDER BY t.txn_date, t.created_at, t.id", $p);
            // v21: a receipt paid more than one way shows how much each payment type took
            $tenders = pos_tenders_of(array_keys($byTxn));
            foreach ($heads as $h) {
                $ls = $byTxn[(int)$h['id']] ?? [];
                $sgn = $h['txn_type'] === 'pos_return' ? -1 : 1;
                $hDisc = 0.0;
                $hAmt = 0.0;
                $hCost = 0.0;
                foreach ($ls as $l) {
                    $hDisc += $sgn * (float)$l['discount_amount'];
                    $hAmt += (float)$l['s_amount'];
                    $hCost += (float)$l['s_cost'];
                }
                $rows[] = [
                    'ref' => ($h['receipt_no'] ?: $h['txn_no']) . ($h['txn_type'] === 'pos_return' ? ' (return)' : '') . ((int)$h['is_voided'] ? ' — VOID' : ''),
                    'time' => $h['created_at'], 'cashier' => $h['cashier'], 'terminal' => $h['terminal'],
                    'customer' => $h['customer'] ?: 'Walk-in', 'payment' => pos_pay_mode($tenders[(int)$h['id']] ?? []) ?: 'Charge account',
                    'qty' => '', 'unit' => '', 'price' => '', 'disc' => r2($hDisc), 'amount' => r2($hAmt),
                    'tax' => r2($sgn * (float)$h['tax_total']), 'total' => r2($sgn * (float)$h['total']),
                    'cost' => r2($hCost), 'margin' => r2($hAmt - $hCost),
                    '_class' => 'group-row', '_links' => ['ref' => Report::txnLink(['txn_type' => $h['txn_type'], 'txn_id' => $h['id']])],
                ];
                foreach ($ls as $l) {
                    $rows[] = [
                        'ref' => trim(($l['item_code'] ?? '') . ' - ' . ($l['item_name'] ?: $l['description']), ' -'),
                        'time' => '', 'cashier' => '', 'terminal' => '', 'customer' => '', 'payment' => '',
                        'qty' => abs((float)($l['uom_qty'] ?? 0)) > 0.000001 ? $sgn * (float)$l['uom_qty'] : (float)$l['s_qty'],
                        'unit' => $l['unit'] ?? '',
                        'price' => abs((float)($l['uom_rate'] ?? 0)) > 0.000001 ? (float)$l['uom_rate'] : (float)$l['rate'],
                        'disc' => r2($sgn * (float)$l['discount_amount']), 'amount' => r2((float)$l['s_amount']),
                        'tax' => '', 'total' => '', 'cost' => r2((float)$l['s_cost']), 'margin' => r2((float)$l['s_amount'] - (float)$l['s_cost']),
                        '_class' => 'indent-1',
                    ];
                    $tot['qty'] += (float)$l['s_qty'];   // totals stay in base units
                }
                $tot['disc'] += $hDisc;
                $tot['amount'] += $hAmt;
                $tot['tax'] += $sgn * (float)$h['tax_total'];
                $tot['total'] += $sgn * (float)$h['total'];
                $tot['cost'] += $hCost;
            }
        }
        $tot['margin'] = r2($tot['amount'] - $tot['cost']);
        foreach (['disc', 'amount', 'tax', 'total', 'cost'] as $k) {
            $tot[$k] = r2($tot[$k]);
        }
        return [
            'columns' => [
                ['key' => 'ref', 'label' => 'Transaction no. / item'],
                ['key' => 'time', 'label' => 'Time', 'type' => 'datetime'],
                ['key' => 'cashier', 'label' => 'Cashier'],
                ['key' => 'terminal', 'label' => 'Terminal'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'payment', 'label' => 'Payment'],
                ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'],
                ['key' => 'unit', 'label' => 'U/M'],
                ['key' => 'price', 'label' => 'Price', 'type' => 'money'],
                ['key' => 'disc', 'label' => 'Discount', 'type' => 'money'],
                ['key' => 'amount', 'label' => 'Net sales', 'type' => 'money'],
                ['key' => 'tax', 'label' => 'VAT', 'type' => 'money'],
                ['key' => 'total', 'label' => 'Receipt total', 'type' => 'money'],
                ['key' => 'cost', 'label' => 'Cost', 'type' => 'money', 'sensitive' => 'cost'],
                ['key' => 'margin', 'label' => 'Margin', 'type' => 'money', 'sensitive' => 'cost'],
            ],
            'rows' => $rows,
            'totals' => $tot,
            'notes' => 'One block per transaction number: the receipt line, then every item sold on it. Returns are shown as negatives.',
        ];
    },
]);

// ------------------------------------------------------------------ v11: POS Sales - Detailed DSP Report

/**
 * The memo the counter writes itself on a sale charged to an account ("Charge sale at Naga Outlet Counter 1"):
 * not a note of the cashier's, so the Memo column leaves it out
 */
function pos_dsp_auto_memo(string $memo, ?string $terminal): bool
{
    return $terminal !== null && $terminal !== '' && $memo === 'Charge sale at ' . $terminal;
}

/**
 * The quantity, unit and price a line was sold in: [qty, unit, price]. The unit of measure it was sold in (a pack,
 * a box of 6) when that quantity at that price makes the line; otherwise the item's own unit, so a crate sold by the
 * kilo shows the kilos weighed at the kilo price.
 */
function pos_dsp_qty(array $l): array
{
    $q = (float)$l['qty'];
    $r = (float)$l['rate'];
    $uq = (float)($l['uom_qty'] ?? 0);
    $ur = (float)($l['uom_rate'] ?? 0);
    if (abs($uq) > 0.000001 && abs($uq * $ur - $q * $r) < 0.01 + abs($q * $r) * 0.0001) {
        return [$uq, (string)(($l['unit'] ?? '') !== '' ? $l['unit'] : ($l['item_unit'] ?? '')), $ur];
    }
    return [$q, (string)(($l['item_unit'] ?? '') !== '' ? $l['item_unit'] : ($l['unit'] ?? '')), $r];
}

/**
 * POS Sales - Detailed DSP Report: every item sold at the counter, one line per item, in the order of the sales.
 * The sales paid at the counter (POS Register and FB POS), the sales charged to a customer's account at the counter
 * (Payment Mode: Credit) and the returns (negative). Voided and suspended sales are left out.
 *   Total Product Price  the line's amount, net of discount and of VAT
 *   Ave. Cost            the item's average cost on the sale: Total Product Cost / Qty
 *   Total Product Cost   the cost of the line (what it took out of inventory)
 *   Margin               Total Product Price less Total Product Cost
 * An item group sold is one line (the group, how many, its price); filtered by an item, the item is shown wherever
 * it was sold, in a group too.
 */
Report::define('pos_sales_dsp', [
    'filters' => ['range', 'site', 'terminal', 'cashier', 'item', 'customer'],
    'filter_order' => ['site', 'terminal', 'cashier', 'item', 'customer'],
    'default_dates' => 'today',
    // printed sideways, like the sheet it follows, and headed the same way in the spreadsheet
    // codes, numbers and names keep to one line; the item description, memo and customer take the room left
    'layout_defaults' => ['orientation' => 'landscape', 'font' => 'small', 'col_wrap' => 1,
        'colw' => 'item_desc:wide,customer:normal,memo:normal,date:narrow,time:narrow,item_code:narrow,payment:narrow,doc_no:narrow,txn_no:narrow,price:narrow,ave_cost:narrow,qty:narrow,unit:narrow,'
            . 'disc:narrow,total_price:narrow,total_cost:narrow,margin:narrow,vat:narrow,gross:narrow,cashier:narrow,terminal:narrow'],
    'export_heading' => true,
    'basis' => function (array $f): string {
        $long = fn(string $d): string => date('F j, Y', strtotime($d));
        $parts = [];
        if (!empty($f['site_id'])) {
            $parts[] = 'Site: ' . DB::value('SELECT name FROM sites WHERE id = :id', ['id' => $f['site_id']]);
        }
        if (!empty($f['terminal_id'])) {
            $parts[] = 'Terminal: ' . DB::value('SELECT name FROM pos_terminals WHERE id = :id', ['id' => $f['terminal_id']]);
        }
        if (!empty($f['user_id'])) {
            $parts[] = 'Cashier: ' . DB::value("SELECT COALESCE(NULLIF(full_name, ''), username) FROM users WHERE id = :id", ['id' => $f['user_id']]);
        }
        if (!empty($f['item_id'])) {
            $parts[] = 'Item: ' . DB::value("SELECT CONCAT(code, ' ', name) FROM items WHERE id = :id", ['id' => $f['item_id']]);
        }
        if (!empty($f['customer_id'])) {
            $parts[] = 'Customer: ' . DB::value('SELECT name FROM customers WHERE id = :id', ['id' => $f['customer_id']]);
        }
        return 'From ' . $long($f['from']) . ' To: ' . $long($f['to']) . ($parts ? '. ' . implode(', ', $parts) : '');
    },
    'run' => function (array $f): array {
        $lines = Report::salesLines($f['from'], $f['to'], ['pos_counter' => true, 'terminal_id' => $f['terminal_id'], 'site_id' => $f['site_id'],
            'created_by' => $f['user_id'] ?? null, 'item_id' => $f['item_id'] ?? null, 'customer_id' => $f['customer_id'] ?? null]);
        $ids = array_values(array_unique(array_map(fn($l) => (int)$l['txn_id'], $lines)));
        $head = [];
        $paid = [];
        if ($ids) {
            [$in, $p] = DB::in('dt', $ids);
            foreach (DB::all("SELECT t.id, t.memo, t.created_at, COALESCE(NULLIF(u.full_name, ''), u.username) AS cashier, pt.name AS terminal
                                FROM transactions t
                                LEFT JOIN users u ON u.id = t.created_by
                                LEFT JOIN pos_terminals pt ON pt.id = t.terminal_id
                               WHERE t.id IN $in", $p) as $h) {
                $head[(int)$h['id']] = $h;
            }
            // the payment types of each sale, in the order they were taken, with how much each took (v21)
            $paid = pos_tenders_of($ids);
        }
        $sites = DB::pairs('SELECT id, name FROM sites');
        $groups = [];
        // v21: a sale paid more than one way shows each payment type with its amount ("GCash: 1,500.00, Cash: 1,000.00")
        $mode = function (array $l) use ($paid): string {
            $tenders = $paid[(int)$l['txn_id']] ?? [];
            if ($l['txn_type'] === 'invoice') {
                return 'Credit';                   // charged to the customer's account at the counter
            }
            if ($l['txn_type'] === 'pos_return') {
                return $tenders ? pos_pay_mode($tenders, ' refund') : 'Refund';
            }
            return pos_pay_mode($tenders);
        };
        $collapse = empty($f['item_id']);
        $rows = [];
        $at = [];
        foreach ($lines as $l) {
            $tid = (int)$l['txn_id'];
            $h = $head[$tid] ?? [];
            $sgn = (int)$l['sgn'];
            $memo = trim((string)($h['memo'] ?? ''));
            if ($l['txn_type'] === 'invoice' && pos_dsp_auto_memo($memo, $h['terminal'] ?? null)) {
                $memo = '';
            }
            $base = [
                'date' => $l['txn_date'], 'payment' => $mode($l), 'memo' => $memo, 'doc_no' => (string)($l['receipt_no'] ?: $l['txn_no']),
                'customer' => $l['customer_id'] ? $l['customer_label'] : 'Walk-in', 'cashier' => (string)($h['cashier'] ?? ''),
                'time' => (string)($h['created_at'] ?? ''), 'txn_no' => (string)$l['txn_no'], 'site' => (string)($sites[(int)$l['site_id']] ?? ''),
                'terminal' => (string)($h['terminal'] ?? ''),
                '_links' => ['doc_no' => Report::txnLink(['txn_type' => $l['txn_type'], 'txn_id' => $tid])],
            ];
            $amt = (float)$l['s_amount'];
            $cost = (float)$l['s_cost'];
            $disc = $sgn * (float)$l['discount_amount'];
            $vat = $sgn * (float)($l['tax_amount'] ?? 0);
            $gref = (int)($l['group_ref'] ?? 0);
            $gid = (int)($l['group_item_id'] ?? 0);
            if ($gid && !isset($groups[$gid])) {
                $groups[$gid] = DB::row('SELECT code, name, unit FROM items WHERE id = :id', ['id' => $gid]) ?: ['code' => '', 'name' => 'Item group', 'unit' => ''];
            }
            if ($collapse && $gref && $gid) {
                // an item group sold: one line, the group at its price (its items and the price variance added up)
                $k = $tid . '|' . $gref;
                if (!isset($at[$k])) {
                    $rows[] = $base + ['item_code' => (string)$groups[$gid]['code'], 'item_desc' => (string)$groups[$gid]['name'],
                        'price' => (float)($l['group_rate'] ?? 0), 'qty' => $sgn * (float)($l['group_qty'] ?? 0), 'unit' => (string)($groups[$gid]['unit'] ?? ''),
                        'total_price' => 0.0, 'total_cost' => 0.0, 'disc' => 0.0, 'vat' => 0.0];
                    $at[$k] = array_key_last($rows);
                }
                $rows[$at[$k]]['total_price'] += $amt;
                $rows[$at[$k]]['total_cost'] += $cost;
                $rows[$at[$k]]['disc'] += $disc;
                $rows[$at[$k]]['vat'] += $vat;
                continue;
            }
            [$q, $unit, $price] = pos_dsp_qty($l);
            $desc = (string)($l['item_name'] ?: $l['description']);
            if ($gid) {
                $desc .= ' (in ' . $groups[$gid]['name'] . ')';
            }
            $rows[] = $base + ['item_code' => (string)($l['item_code'] ?? ''), 'item_desc' => $desc, 'price' => $price, 'qty' => $sgn * $q, 'unit' => $unit,
                'total_price' => $amt, 'total_cost' => $cost, 'disc' => $disc, 'vat' => $vat];
        }
        $tot = ['date' => 'TOTAL', 'total_price' => 0.0, 'total_cost' => 0.0, 'margin' => 0.0, 'disc' => 0.0, 'vat' => 0.0, 'gross' => 0.0];
        foreach ($rows as &$r) {
            foreach (['total_price', 'total_cost', 'disc', 'vat'] as $x) {
                $r[$x] = r2($r[$x]);
            }
            $r['ave_cost'] = abs($r['qty']) > 0.000001 ? round($r['total_cost'] / $r['qty'], 4) : 0.0;
            $r['margin'] = r2($r['total_price'] - $r['total_cost']);
            $r['gross'] = r2($r['total_price'] + $r['vat']);
            foreach (['total_price', 'total_cost', 'margin', 'disc', 'vat', 'gross'] as $x) {
                $tot[$x] += $r[$x];
            }
        }
        unset($r);
        foreach (['total_price', 'total_cost', 'margin', 'disc', 'vat', 'gross'] as $x) {
            $tot[$x] = r2($tot[$x]);
        }
        return [
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'time', 'label' => 'Time', 'type' => 'datetime', 'optional' => true],
                ['key' => 'item_code', 'label' => 'Item Code'],
                ['key' => 'item_desc', 'label' => 'Item Description'],
                ['key' => 'payment', 'label' => 'Payment Mode'],
                ['key' => 'memo', 'label' => 'Memo'],
                ['key' => 'doc_no', 'label' => 'DR No./Invoice No.'],
                ['key' => 'txn_no', 'label' => 'Transaction No.', 'optional' => true],
                ['key' => 'customer', 'label' => 'Customer Name'],
                ['key' => 'price', 'label' => 'Price', 'type' => 'money'],
                ['key' => 'ave_cost', 'label' => 'Ave. Cost', 'type' => 'money', 'sensitive' => 'cost', 'export_decimals' => 4],
                ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'],
                ['key' => 'unit', 'label' => 'Unit of Measure'],
                ['key' => 'disc', 'label' => 'Discount', 'type' => 'money', 'optional' => true],
                ['key' => 'total_price', 'label' => 'Total Product Price', 'type' => 'money'],
                ['key' => 'total_cost', 'label' => 'Total Product Cost', 'type' => 'money', 'sensitive' => 'cost'],
                ['key' => 'margin', 'label' => 'Margin', 'type' => 'money', 'sensitive' => 'cost'],
                ['key' => 'vat', 'label' => 'VAT', 'type' => 'money', 'optional' => true],
                ['key' => 'gross', 'label' => 'Total with VAT', 'type' => 'money', 'optional' => true],
                ['key' => 'cashier', 'label' => 'Cashier'],
                ['key' => 'site', 'label' => 'Site', 'optional' => true],
                ['key' => 'terminal', 'label' => 'Terminal', 'optional' => true],
            ],
            'rows' => $rows,
            'totals' => $tot,
            'notes' => 'One line per item sold at the counter. Payment Mode is how the sale was paid; Credit is a sale charged to the customer\'s account. '
                . 'A sale paid more than one way shows each payment type with the amount it took on the whole receipt (GCash: 1,500.00, Cash: 1,000.00). '
                . 'Returns are negative. Total Product Price is net of discounts and VAT, and Margin is Total Product Price less Total Product Cost.',
        ];
    },
]);

// ------------------------------------------------------------------ v38: Cash Count Sheet (Point of Sale > Reports)

/** The completed shifts the Shift filter offers, newest first (of the cashier chosen, or of the user alone) */
function pos_ccs_shifts(?int $only = null): array
{
    $cashier = $only ?: (int)g('cashier_id');
    $sql = "SELECT s.*, t.name AS terminal, t.site_id, si.name AS site, COALESCE(NULLIF(u.full_name, ''), u.username) AS cashier
              FROM pos_shifts s JOIN pos_terminals t ON t.id = s.terminal_id JOIN sites si ON si.id = t.site_id JOIN users u ON u.id = s.cashier_id
             WHERE s.status = 'closed'";
    $p = [];
    if ($cashier) {
        $sql .= ' AND s.cashier_id = :c';
        $p['c'] = $cashier;
    }
    [$sf, $sp] = Access::siteFilter('t.site_id', 'ccst');
    $out = [];
    foreach (DB::all($sql . $sf . ' ORDER BY s.closed_at DESC LIMIT 300', $p + $sp) as $s) {
        $out[(int)$s['id']] = $s['cashier'] . ', ' . $s['terminal'] . ', ' . fdatetime($s['opened_at']) . ' to ' . fdatetime($s['closed_at']);
    }
    return $out;
}

Report::define('pos_cash_count', [
    'filters' => ['range', 'terminal'],
    'default_dates' => 'today',
    'sortable' => false,
    'extra_filters' => [
        'cashier_id' => ['Cashier', function () {
            $only = pos_endinv_only();
            $all = inv_move_cashiers();
            return $only ? array_intersect_key($all, [$only => 1]) + [$only => (string)(Auth::user()['full_name'] ?? 'Me')] : $all;
        }],
        'shift_id' => ['Shift', fn() => pos_ccs_shifts(pos_endinv_only()), 'Every completed shift of the dates', true, true],
    ],
    'filter_hook' => function (array $f): array {
        $only = pos_endinv_only();
        if ($only) {
            $f['cashier_id'] = (string)$only;
            // a cashier opening the report: the sheet of their latest completed shift
            if ((string)($f['shift_id'] ?? '') === '' && !isset($_GET['from'])) {
                $f['shift_id'] = (string)(int)DB::value("SELECT id FROM pos_shifts WHERE cashier_id = :c AND status = 'closed' ORDER BY closed_at DESC LIMIT 1", ['c' => $only]);
            }
        }
        if ((int)($f['shift_id'] ?? 0) && !isset(pos_ccs_shifts($only)[(int)$f['shift_id']])) {
            $f['shift_id'] = '';
        }
        return $f;
    },
    'basis' => function (array $f): string {
        return (int)($f['shift_id'] ?? 0) ? 'One completed shift' : 'Completed shifts with business dates ' . fdate($f['from']) . ' to ' . fdate($f['to']);
    },
    'layout_defaults' => ['prepared_by' => 1, 'sign_labels' => "Remitted by:\nReceived by:"],
    // v39: printed on a quarter of a Letter or Government Legal sheet, and saved as a PDF of that size
    'print_view' => 'pos_ccs_print',
    'pdf' => 'pos_ccs_pdf',
    'run' => function (array $f): array {
        $sid = (int)($f['shift_id'] ?? 0);
        $shifts = pos_ccs_list($f);
        $rows = [];
        $grand = 0.0;
        foreach ($shifts as $s) {
            $sheet = CashCount::forShift((int)$s['id']);
            $rows[] = ['what' => 'Date cover: ' . fdatetime($s['opened_at']) . ' to ' . fdatetime($s['closed_at']) . '. Cashier name: ' . $s['cashier'] . '. ' . $s['terminal'],
                '_class' => 'group-row', '_links' => ['what' => Report::link('pos.shifts', ['a' => 'shift', 'id' => $s['id']])]];
            $total = 0.0;
            if ($sheet) {
                foreach (CashCount::DENOMS as $kind => $denoms) {
                    $first = true;
                    foreach ($denoms as $d) {
                        $q = (int)($sheet[$kind][$d] ?? 0);
                        if (!$sid && $q === 0) {
                            continue;
                        }
                        $amt = r2($q * (float)$d);
                        $total += $amt;
                        $rows[] = ['what' => $first ? CashCount::KINDS[$kind] : '', 'denom' => CashCount::label($d), 'qty' => $q ?: '', 'amount' => $q ? $amt : '', '_class' => 'indent-1'];
                        $first = false;
                    }
                }
                $total = r2($total);
                $rows[] = ['what' => 'Total cash', 'amount' => $total, '_class' => 'subtotal-row'];
                if (abs($total - (float)$s['counted_cash']) >= 0.005) {
                    // the cash counted was corrected afterwards without counting the sheet again
                    $rows[] = ['what' => 'Cash counted, as corrected after this count', 'amount' => r2((float)$s['counted_cash']), '_class' => 'indent-1'];
                }
            } else {
                $total = r2((float)$s['counted_cash']);
                $rows[] = ['what' => 'No Cash Count Sheet was kept for this shift (counted without it). Cash counted', 'amount' => $total, '_class' => 'indent-1'];
            }
            $rows[] = ['what' => 'Expected cash in drawer', 'amount' => r2((float)$s['expected_cash']), '_class' => 'indent-1'];
            $rows[] = ['what' => 'Over / (short)', 'amount' => r2((float)$s['over_short']), '_class' => 'indent-1'];
            $grand += $total;
        }
        return [
            'grouped' => true,
            'columns' => [['key' => 'what', 'label' => ''], ['key' => 'denom', 'label' => 'Denomination', 'align' => 'end'],
                ['key' => 'qty', 'label' => 'Qty.', 'type' => 'qty'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money']],
            'rows' => $rows,
            'totals' => count($shifts) > 1 ? ['what' => 'TOTAL CASH (' . count($shifts) . ' shifts)', 'amount' => r2($grand)] : null,
            'notes' => 'The bills and coins counted in the drawer when each shift was closed (Shifts, Cash Drops &amp; Readings &gt; Close register, Cash counted in drawer). '
                . 'Choose a <strong>Shift</strong> for the sheet of one shift with every denomination; without one, every completed shift of the dates is listed with the bills and coins counted. Click a shift to open it.',
        ];
    },
]);

/** The completed shifts of the report: one chosen, or those of the dates (cashier, terminal) */
function pos_ccs_list(array $f): array
{
    $sid = (int)($f['shift_id'] ?? 0);
        $sql = "SELECT s.*, t.name AS terminal, COALESCE(NULLIF(u.full_name, ''), u.username) AS cashier
                  FROM pos_shifts s JOIN pos_terminals t ON t.id = s.terminal_id JOIN users u ON u.id = s.cashier_id WHERE s.status = 'closed'";
        $p = [];
        if ($sid) {
            $sql .= ' AND s.id = :s';
            $p['s'] = $sid;
        } else {
            $sql .= ' AND s.business_date BETWEEN :f AND :t';
            $p += ['f' => $f['from'], 't' => $f['to']];
            if ((int)($f['cashier_id'] ?? 0)) {
                $sql .= ' AND s.cashier_id = :c';
                $p['c'] = (int)$f['cashier_id'];
            }
            if ($f['terminal_id']) {
                $sql .= ' AND s.terminal_id = :term';
                $p['term'] = $f['terminal_id'];
            }
        }
        [$sf, $sp] = Access::siteFilter('t.site_id', 'ccsr');
        $shifts = DB::all($sql . $sf . ' ORDER BY s.closed_at, s.id', $p + $sp);
    return $shifts;
}

/** The two papers of the printed sheet: a quarter of a Letter sheet, or of a Government Legal (8.5 x 13 in) sheet */
const POS_CCS_PAPERS = [
    'letter4' => ['1/4 Letter (4.25 x 5.5 in)', 4.25, 5.5],
    'legal4'  => ['1/4 Government Legal (4.25 x 6.5 in)', 4.25, 6.5],
];

/** The paper asked for (?paper=), Letter quarter when none */
function pos_ccs_paper(): string
{
    return isset(POS_CCS_PAPERS[(string)g('paper')]) ? (string)g('paper') : 'letter4';
}

/** The printed page: one quarter sheet per shift, with the paper to choose and Print / Save as PDF */
function pos_ccs_print(array $f, array $rows, array $data, string $title): void
{
    $paper = pos_ccs_paper();
    [, $pw, $ph] = POS_CCS_PAPERS[$paper];
    $company = (string)Settings::get('company_name');
    $shifts = pos_ccs_list($f);
    echo '<style id="ccsPage">@page { size: ' . $pw . 'in ' . $ph . 'in; margin: 0; }</style>';
    echo '<div class="ccs-bar no-print"><label class="form-label mb-0" for="ccsPaper">Paper</label>'
        . '<select class="form-select form-select-sm" id="ccsPaper" data-no-combo>';
    foreach (POS_CCS_PAPERS as $k => [$label]) {
        echo '<option value="' . h($k) . '"' . ($k === $paper ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select><button class="btn btn-primary btn-sm" type="button" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>'
        . '<a class="btn btn-outline-primary btn-sm" id="ccsPdf" href="' . h(current_url(['print' => null, 'pdf' => '1', 'paper' => $paper])) . '"><i class="bi bi-file-earmark-pdf"></i> Save as PDF</a>'
        . '<a class="btn btn-outline-secondary btn-sm" href="' . h(current_url(['print' => null, 'paper' => null])) . '">Back</a></div>';
    echo '<div class="ccs-sheets paper-' . h($paper) . '" id="ccsSheets">';
    if (!$shifts) {
        echo '<p class="text-muted text-center py-4">No completed shift for these settings.</p>';
    }
    foreach ($shifts as $s) {
        $sheet = CashCount::forShift((int)$s['id']);
        $total = 0.0;
        echo '<section class="ccs-sheet"><div class="ccs-co">' . h($company) . '</div><div class="ccs-title">Cash Count Sheet</div>'
            . '<div class="ccs-info"><div><span>Date cover:</span> ' . h(fdatetime($s['opened_at'])) . ' to ' . h(fdatetime($s['closed_at'])) . '</div>'
            . '<div><span>Cashier name:</span> <strong>' . h($s['cashier']) . '</strong></div><div><span>Terminal:</span> ' . h($s['terminal']) . '</div></div>'
            . '<table class="ccs-table"><thead><tr><th></th><th class="num">Denom.</th><th class="num">Qty.</th><th class="num">Amount</th></tr></thead><tbody>';
        foreach (CashCount::DENOMS as $kind => $denoms) {
            $first = true;
            foreach ($denoms as $d) {
                $q = (int)($sheet[$kind][$d] ?? 0);
                $amt = r2($q * (float)$d);
                $total += $amt;
                echo '<tr' . ($first ? ' class="ccs-first"' : '') . '><td>' . ($first ? h(CashCount::KINDS[$kind]) : '') . '</td><td class="num">' . h(CashCount::label($d)) . '</td>'
                    . '<td class="num">' . ($q ? number_format($q) : '') . '</td><td class="num">' . ($q ? money($amt) : '') . '</td></tr>';
                $first = false;
            }
        }
        $total = $sheet ? r2($total) : r2((float)$s['counted_cash']);
        echo '</tbody><tfoot><tr class="ccs-total"><td colspan="3">Total cash</td><td class="num">' . money($total) . '</td></tr>'
            . ($sheet && abs($total - (float)$s['counted_cash']) >= 0.005 ? '<tr><td colspan="3">Cash counted (corrected)</td><td class="num">' . money($s['counted_cash']) . '</td></tr>' : '')
            . '<tr><td colspan="3">Expected cash in drawer</td><td class="num">' . money($s['expected_cash']) . '</td></tr>'
            . '<tr><td colspan="3">Over / (short)</td><td class="num">' . money($s['over_short']) . '</td></tr></tfoot></table>'
            . (!$sheet ? '<div class="ccs-note">No Cash Count Sheet was kept for this shift; the total is the cash counted.</div>' : '')
            . '<div class="ccs-sign"><div><span class="ccs-lab">Remitted by:</span><span class="ccs-line"></span><span class="ccs-name">' . h($s['cashier']) . '</span><span class="ccs-cap">Cashier</span></div>'
            . '<div><span class="ccs-lab">Received by:</span><span class="ccs-line"></span><span class="ccs-name">&nbsp;</span><span class="ccs-cap">&nbsp;</span></div></div>'
            . '</section>';
    }
    echo '</div>';
    $sizes = json_encode(array_map(fn($p) => [$p[1], $p[2]], POS_CCS_PAPERS));
    echo '<script>(function () {
  var sel = document.getElementById("ccsPaper"), box = document.getElementById("ccsSheets"), st = document.getElementById("ccsPage"), pdf = document.getElementById("ccsPdf");
  var sizes = ' . $sizes . ';
  if (!sel) { return; }
  sel.addEventListener("change", function () {
    var s = sizes[sel.value];
    st.textContent = "@page { size: " + s[0] + "in " + s[1] + "in; margin: 0; }";
    box.className = "ccs-sheets paper-" + sel.value;
    pdf.href = pdf.href.replace(/([?&]paper=)[^&]*/, "$1" + sel.value);
    try { var u = new URL(window.location.href); u.searchParams.set("paper", sel.value); history.replaceState(null, "", u.toString()); } catch (e) {}
  });
})();</script>';
}

/** Save as PDF: the same quarter sheets, one shift to a page of that size */
function pos_ccs_pdf(array $f, array $rows, array $data, string $title, string $file): never
{
    $paper = pos_ccs_paper();
    [, $pwIn, $phIn] = POS_CCS_PAPERS[$paper];
    $pw = $pwIn * 72;
    $ph = $phIn * 72;
    $pdf = new SimplePdf($pw, $ph, $title);
    $company = (string)Settings::get('company_name');
    $shifts = pos_ccs_list($f);
    $m = 18.0;
    $legal = $paper === 'legal4';
    $rh = $legal ? 14.2 : 11.2;
    $fs = $legal ? 7.8 : 7.2;
    $xs = [$m, $m + 70, $m + 150, $pw - $m];   // label, denomination (right edge), qty (right edge), amount (right edge)
    if (!$shifts) {
        $pdf->addPage();
        $pdf->text($pw / 2, 60, 'No completed shift for these settings.', 9, false, 'C', 0.4);
    }
    foreach ($shifts as $s) {
        $pdf->addPage();
        $sheet = CashCount::forShift((int)$s['id']);
        $y = $m + 4;
        $pdf->text($pw / 2, $y + 8, $company, 8.5, true, 'C', 0.15);
        $y += 11;
        $pdf->text($pw / 2, $y + 11, 'CASH COUNT SHEET', 11, true, 'C', 0);
        $y += 17;
        $pdf->text($m, $y + 7, 'Date cover: ' . fdatetime($s['opened_at']) . ' to ' . fdatetime($s['closed_at']), 6.8, false, 'L', 0.15);
        $y += 9;
        $pdf->text($m, $y + 7, 'Cashier name: ' . $s['cashier'] . '    Terminal: ' . $s['terminal'], 6.8, false, 'L', 0.15);
        $y += 12;
        $pdf->fill($m, $y, $pw - 2 * $m, $rh, 0.92);
        $pdf->text($xs[1] + 30, $y + $rh - 3.2, 'Denom.', $fs, true, 'R', 0.2);
        $pdf->text($xs[2] + 20, $y + $rh - 3.2, 'Qty.', $fs, true, 'R', 0.2);
        $pdf->text($xs[3] - 3, $y + $rh - 3.2, 'Amount', $fs, true, 'R', 0.2);
        $y += $rh;
        $total = 0.0;
        foreach (CashCount::DENOMS as $kind => $denoms) {
            $first = true;
            foreach ($denoms as $d) {
                $q = (int)($sheet[$kind][$d] ?? 0);
                $amt = r2($q * (float)$d);
                $total += $amt;
                if ($first) {
                    $pdf->line($m, $y, $pw - $m, $y, 0.5, 0.55);
                    $pdf->text($m + 3, $y + $rh - 3.2, CashCount::KINDS[$kind], $fs, true, 'L', 0.1);
                }
                $pdf->text($xs[1] + 30, $y + $rh - 3.2, CashCount::label($d), $fs, false, 'R', 0);
                if ($q) {
                    $pdf->text($xs[2] + 20, $y + $rh - 3.2, number_format($q), $fs, false, 'R', 0);
                    $pdf->text($xs[3] - 3, $y + $rh - 3.2, number_format($amt, 2), $fs, false, 'R', 0);
                }
                $pdf->line($xs[1] - 10, $y + $rh, $pw - $m, $y + $rh, 0.25, 0.85);
                $y += $rh;
                $first = false;
            }
        }
        $total = $sheet ? r2($total) : r2((float)$s['counted_cash']);
        $pdf->line($m, $y, $pw - $m, $y, 0.9, 0.2);
        $pdf->fill($m, $y + 0.5, $pw - 2 * $m, $rh + 1, 0.95);
        $pdf->text($m + 3, $y + $rh - 2.6, 'TOTAL CASH', $fs + 0.6, true, 'L', 0);
        $pdf->text($xs[3] - 3, $y + $rh - 2.6, number_format($total, 2), $fs + 0.6, true, 'R', 0);
        $y += $rh + 2;
        $extra = [];
        if ($sheet && abs($total - (float)$s['counted_cash']) >= 0.005) {
            $extra[] = ['Cash counted (corrected)', (float)$s['counted_cash']];
        }
        $extra[] = ['Expected cash in drawer', (float)$s['expected_cash']];
        $extra[] = ['Over / (short)', (float)$s['over_short']];
        foreach ($extra as [$label, $v]) {
            $pdf->text($m + 3, $y + $rh - 3.2, $label, $fs, false, 'L', 0.2);
            $pdf->text($xs[3] - 3, $y + $rh - 3.2, $v < 0 ? '(' . number_format(-$v, 2) . ')' : number_format($v, 2), $fs, false, 'R', 0.2);
            $y += $rh - 1;
        }
        if (!$sheet) {
            $pdf->text($m + 3, $y + 8, 'No Cash Count Sheet was kept for this shift; the total is the cash counted.', 6.2, false, 'L', 0.45);
            $y += 10;
        }
        // Remitted by (the cashier) and Received by, at the foot of the sheet
        $sy = max($y + 26, $ph - $m - 26);
        $cw = ($pw - 2 * $m - 14) / 2;
        foreach ([['Remitted by:', (string)$s['cashier'], 'Cashier'], ['Received by:', '', '']] as $i => [$lab, $name, $cap]) {
            $sx = $m + $i * ($cw + 14);
            $lw = $pdf->textWidth($lab, 6.8, true) + 3;
            $pdf->text($sx, $sy, $lab, 6.8, true, 'L', 0.15);
            $pdf->line($sx + $lw, $sy + 1, $sx + $cw, $sy + 1, 0.6, 0.2);
            if ($name !== '') {
                $pdf->text($sx + $lw + ($cw - $lw) / 2, $sy + 9, $pdf->fit($name, $cw - $lw, 6.6, true), 6.6, true, 'C', 0.1);
            }
            if ($cap !== '') {
                $pdf->text($sx + $lw + ($cw - $lw) / 2, $sy + 17, $cap, 6.2, false, 'C', 0.45);
            }
        }
    }
    $pdf->download($file);
}
