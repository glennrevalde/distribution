<?php
declare(strict_types=1);

// ------------------------------------------------------------------ v12: Unserved Dispatch Requests (Inventory > Reports)

/**
 * What the DSPs / cashiers asked the warehouses for and were not sent: each line of a dispatch request (an item in
 * the unit it was asked in) with what was asked, allocated by the dispatcher and actually dispatched, and the
 * difference, Unserved = Requested less Dispatched. It documents the sales lost when an order of a DSP is not served.
 *   Dispatched     what the dispatches made for the request sent, in the unit of the line: crates count as crates,
 *                  the loose stock goes to the bigger units first (a box of 20 packs, then the packs)
 *   Est. sales lost  the unserved quantity at the item's selling price (a crate at the average weight of the item's
 *                  crates): an estimate of the sale the stock could have made
 * Cancelled requests are left out. Filtered by the dates, the site, the DSP / cashier and the item; exported to a
 * spreadsheet or to a CSV file.
 */
Report::define('dispatch_unserved', [
    'filters' => ['range', 'site'],
    'filter_labels' => ['site' => 'Request for'],
    'default_dates' => 'this_month',
    'export_csv' => true,
    'extra_filters' => [
        'dsp' => ['DSP / cashier', fn() => DispatchRequests::ready() ? DispatchRequests::dsps() : [], 'All DSPs'],
        'ditem' => ['Item', fn() => Lookup::itemPairs("is_active = 1 AND item_type IN ('inventory','assembly')"), 'All items'],
        'lines' => ['Show', fn() => ['' => 'Unserved lines', 'all' => 'Every line'], null],
    ],
    'layout_defaults' => ['orientation' => 'landscape', 'col_wrap' => 1,
        'colw' => 'date:narrow,request_no:narrow,dsp:normal,item_code:narrow,item_desc:normal,requested:narrow,allocated:narrow,dispatched:narrow,unserved:narrow,pct:narrow,value:narrow'],
    'run' => function (array $f): array {
        $cols = [
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'request_no', 'label' => 'Request No.'],
            ['key' => 'site', 'label' => 'Request for', 'optional' => true],
            ['key' => 'dsp', 'label' => 'DSP / Cashier'],
            ['key' => 'item_code', 'label' => 'Item Code'],
            ['key' => 'item_desc', 'label' => 'Item Description'],
            ['key' => 'unit', 'label' => 'Unit'],
            ['key' => 'requested', 'label' => 'Requested', 'type' => 'qty'],
            ['key' => 'allocated', 'label' => 'Allocated', 'type' => 'qty'],
            ['key' => 'dispatched', 'label' => 'Dispatched', 'type' => 'qty'],
            ['key' => 'unserved', 'label' => 'Unserved', 'type' => 'qty'],
            ['key' => 'pct', 'label' => 'Unserved %', 'type' => 'pct', 'optional' => true],
            ['key' => 'value', 'label' => 'Est. Sales Lost', 'type' => 'money'],
            ['key' => 'status', 'label' => 'Status', 'optional' => true],
            ['key' => 'placed_by', 'label' => 'Placed by', 'optional' => true],
            ['key' => 'dispatches', 'label' => 'Dispatches', 'optional' => true],
        ];
        if (!DispatchRequests::ready()) {
            return ['columns' => $cols, 'rows' => [], 'totals' => [], 'notes' => 'Run database/migrations/2027_06_14_dispatch_requests.sql to keep the dispatch requests of the DSPs.'];
        }
        $w = "d.status <> 'cancelled' AND d.request_date BETWEEN :f AND :t";
        $p = ['f' => $f['from'], 't' => $f['to']];
        if (!empty($f['site_id'])) {
            $w .= ' AND d.site_id = :s';
            $p['s'] = $f['site_id'];
        }
        if ((int)($f['dsp'] ?? 0)) {
            $w .= ' AND COALESCE(d.sales_rep_id, s.sales_rep_id) = :rep';
            $p['rep'] = (int)$f['dsp'];
        }
        [$sf, $sp] = Access::siteFilter('d.site_id', 'dus');
        $ids = array_map('intval', DB::column("SELECT d.id FROM dispatch_requests d JOIN sites s ON s.id = d.site_id WHERE $w $sf ORDER BY d.request_date, d.site_id", $p + $sp));
        $reqs = [];
        foreach ($ids as $id) {
            $reqs[] = DispatchRequests::load($id);
        }
        $disp = DispatchRequests::dispatched($ids);
        $item = (int)($f['ditem'] ?? 0);
        $all = ($f['lines'] ?? '') === 'all';
        $itemIds = [];
        foreach ($reqs as $r) {
            foreach ($r['lines'] as $iid => $_) {
                $itemIds[$iid] = 1;
            }
        }
        $info = [];
        $avgCrate = [];
        if ($itemIds) {
            [$in, $ip] = DB::in('dui', array_keys($itemIds));
            foreach (DB::all("SELECT id, code, name, sales_price FROM items WHERE id IN $in", $ip) as $it) {
                $info[(int)$it['id']] = $it;
            }
            if (Crates::ready()) {
                $avgCrate = DB::pairs("SELECT item_id, AVG(qty_in) FROM crates WHERE item_id IN $in AND qty_in > 0 GROUP BY item_id", $ip);
            }
        }
        $units = DispatchRequests::units(array_keys($itemIds));
        $rows = [];
        $tot = ['date' => 'TOTAL', 'value' => 0.0];
        foreach ($reqs as $r) {
            $d = $disp[$r['id']] ?? [];
            $served = DispatchRequests::served($r, $d);
            $st = DispatchRequests::statusText(DispatchRequests::status($r, $d));
            $txns = [];
            foreach (DispatchRequests::dispatches($r['id']) as $x) {
                if (!(int)$x['is_voided']) {
                    $txns[] = $x['txn_no'];
                }
            }
            foreach ($r['lines'] as $iid => $byUnit) {
                if ($item && $iid !== $item) {
                    continue;
                }
                foreach ($byUnit as $uid => $l) {
                    $got = (float)($served[$iid][$uid] ?? 0);
                    $left = round(max(0.0, $l['qty'] - $got), 4);
                    if (!$all && $left <= 0.00005) {
                        continue;
                    }
                    $al = array_sum($r['alloc'][$iid][$uid] ?? []);
                    $u = $units[$iid][$uid] ?? ['crate' => $l['crate'], 'code' => $l['code'], 'name' => $l['code']];
                    $price = (float)($info[$iid]['sales_price'] ?? 0);
                    $base = $l['crate'] ? $left * (float)($avgCrate[$iid] ?? 0) : $left * $l['factor'];
                    $value = r2($base * $price);
                    $rows[] = [
                        'date' => $r['request_date'], 'request_no' => $r['request_no'], 'site' => $r['site_name'], 'dsp' => (string)($r['dsp_name'] ?? ''),
                        'item_code' => (string)($info[$iid]['code'] ?? ''), 'item_desc' => (string)($info[$iid]['name'] ?? ''),
                        'unit' => DispatchRequests::unitLabel($u), 'requested' => $l['qty'], 'allocated' => $al, 'dispatched' => $got, 'unserved' => $left,
                        'pct' => $l['qty'] > 0 ? round($left / $l['qty'] * 100, 2) : 0.0, 'value' => $value, 'status' => $st,
                        'placed_by' => (string)($r['requested_name'] ?? ''), 'dispatches' => implode(', ', $txns),
                        '_links' => ['request_no' => Report::link('inv.dispatch_requests', ['a' => 'view', 'id' => $r['id']])],
                    ];
                    $tot['value'] += $value;
                }
            }
        }
        $tot['value'] = r2($tot['value']);
        return [
            'columns' => $cols,
            'rows' => $rows,
            'totals' => $rows ? $tot : [],
            'notes' => 'Unserved is what was requested less what was dispatched for the request. Est. Sales Lost prices the unserved quantity at the item\'s selling price '
                . '(a crate at the average weight of the item\'s crates).',
        ];
    },
]);
