<?php
declare(strict_types=1);

require_once APP_ROOT . '/modules/txn/_common.php';
require_once APP_ROOT . '/modules/txn/_grids.php';
require_once APP_ROOT . '/modules/inventory/_stockmove.php';

/**
 * v4 distribution: Inventory > Dispatch Inventory.
 *
 * Stock sent from one site (the cold storage) to another (a van store, an outlet), the way Transfer Inventory moves
 * it, with these differences:
 *  - Conversion: on a line of an item kept in crates, "Kilos to Crates" (or "Packs to Sacks": whatever the item's
 *    container unit is) puts loose stock into crates as it is dispatched. The user picks the production / expiry
 *    group the kilos come from; the crate numbers follow on from the last one used (typing over a number carries on
 *    from it); each crate's weight is typed as the dispatch figure the scale shows (1330 = 13.30 kg). The quantity
 *    does not change: the kilos leave the loose stock and go on in crates, with the group's dates.
 *  - Crates already on hand are picked with Find figure (the weights that start with the digits typed) and a
 *    dispatch figure, checked against the crate's own weight (a crate goes whole).
 *  - Every quantity shows its unit, and what it is made of when the item has two or more units.
 * A dispatch posts as a transfer: no journal entry, the value moves between the sites at average cost.
 *
 * v8: many sites to one. "From sites" takes one site or several (a cold storage and an outlet, say), and each line
 * names the site its stock leaves from; everything arrives at the one To site. "Stock at the sites" lists what each
 * site chosen holds, with the site's marker on every row, its loose kilos, its crates and its earliest expiry; the
 * filter narrows it to an item, and Add puts the item on a line with that site. Each line takes its date groups and
 * its crates from its own site, so the production and expiry dates are followed as before.
 */
$pageKey = 'inv.dispatch';
$type = 'inventory_dispatch';
if (txn_common_actions($pageKey, [$type])) {
    return;
}
$a = g('a', 'list');

/**
 * v12: the requests of the DSPs that Dispatch Allocation allocated and that still have something to send (the date and
 * the week before): one card each; a click opens a new dispatch filled from it.
 */
$waitingPanel = function (?int $current = null) use ($pageKey): string {
    if (!DispatchRequests::ready() || !Access::can($pageKey, 'create')) {
        return '';
    }
    $list = DispatchRequests::toDispatch(today());
    if (!$list) {
        return '';
    }
    $html = '<section class="card ds-waiting no-print" aria-labelledby="dsWaitTitle"><div class="ds-waiting-head"><h2 id="dsWaitTitle">Allocated requests to dispatch</h2>'
        . '<span>From Dispatch Allocation. Choose a DSP to fill the dispatch with its items, warehouses, crates and quantities.</span></div><div class="ds-waiting-list">';
    foreach ($list as $r) {
        $on = $current === $r['id'];
        $html .= '<a class="ds-wait' . ($on ? ' is-on' : '') . '" href="' . h(url($pageKey, ['a' => 'new', 'request' => $r['id']])) . '"' . ($on ? ' aria-current="true"' : '') . '>'
            . '<span class="ds-wait-site">' . SiteMark::html($r['site_id'], $r['site_name']) . '</span>'
            . '<span class="ds-wait-dsp">' . h($r['dsp_name'] ?: 'No DSP set') . '</span>'
            . '<span class="ds-wait-meta">' . h($r['request_no']) . ($r['request_date'] !== today() ? ', ' . h(fdate($r['request_date'])) : '') . ($r['dispatched'] ? ', partly dispatched' : '') . '</span>'
            . '<span class="ds-wait-left">' . $r['items'] . ' item' . ($r['items'] === 1 ? '' : 's') . ': ' . h(DispatchRequests::leftText($r)) . '</span>'
            . '<span class="ds-wait-go"><i class="bi bi-truck"></i> ' . ($on ? 'On the form below' : 'Prepare dispatch') . '</span></a>';
    }
    return $html . '</div></section>';
};

if ($a === 'list') {
    render_txn_list($pageKey, [$type], 'Inventory Dispatches', ['statuses' => ['open' => 'Posted', 'void' => 'Void'], 'new_label' => 'New dispatch', 'site_cols' => true,
        'before_table' => $waitingPanel()]);
    return;
}
$edit = null;
if ($a === 'edit') {
    Access::require($pageKey, 'edit');
    $edit = Txn::load(gint('id') ?? 0);
    if (!$edit || $edit['txn_type'] !== $type) {
        flash('warning', 'Dispatch not found.');
        redirect(url($pageKey));
    }
    if ((int)$edit['is_voided'] === 1) {
        flash('warning', 'A voided dispatch cannot be edited.');
        redirect(Txn::url($edit));
    }
    foreach (array_unique(array_merge([(int)$edit['site_id']], array_map('intval', DB::column('SELECT DISTINCT site_id FROM transaction_lines WHERE txn_id = :t AND site_id IS NOT NULL', ['t' => $edit['id']])))) as $es) {
        if ($es && !Access::siteAllowed($es)) {
            Access::denyPage($pageKey, 'edit a dispatch of another site on');
        }
    }
    // v15: a dispatch of crates is edited too: the crates kept as they were stay where they are, the others go back
} else {
    Access::require($pageKey, 'create');
}
$items = Lookup::itemPairs("is_active = 1 AND item_type IN ('inventory','assembly')");
$editLines = $edit ? array_values(array_filter(Txn::lines((int)$edit['id']), fn($l) => !empty($l['item_id']))) : [];
foreach ($editLines as $l) {
    if (!isset($items[(int)$l['item_id']]) && ($it = item_cache((int)$l['item_id']))) {
        $items[(int)$it['id']] = $it['code'] . ' ' . $it['name'];
    }
}
$sites = Lookup::sites();
$siteNames = Lookup::sites(false);

/** v8: the site each line of a dispatch leaves from (the dispatch's own site for lines saved before v8) */
$lineSite = fn(array $l, ?array $t): int => (int)($l['site_id'] ?? 0) ?: (int)($t['site_id'] ?? 0);

/** What this dispatch itself took out of each site, by site and item (added back to what is available when it is edited) */
$ownOut = function (?array $edit) use ($lineSite): array {
    $out = [];
    if ($edit) {
        foreach (Txn::lines((int)$edit['id']) as $l) {
            if ($l['item_id']) {
                $s = $lineSite($l, $edit);
                $out[$s][(int)$l['item_id']] = ($out[$s][(int)$l['item_id']] ?? 0.0) + (float)$l['qty'];
            }
        }
    }
    return $out;
};

/** v8: the sites the stock comes from, as sent (from_sites[]), or the single site of a form sent before v8 */
$postedFrom = function (): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['from_sites'] ?? [])))));
    if (!$ids && pint('site_id')) {
        $ids = [pint('site_id')];
    }
    return $ids;
};

handle_post(function () use ($pageKey, $type, $edit, $ownOut, $postedFrom, $siteNames) {
    $to = pint('site2_id');
    $fromSites = $postedFrom();
    if (!$to) {
        fail('Choose the site the stock goes to (To site).');
    }
    if (!$fromSites) {
        fail('Choose the site or sites the stock comes from (From sites).');
    }
    foreach ($fromSites as $fs) {
        if ($fs === $to) {
            fail(($siteNames[$fs] ?? 'The To site') . ' is the site the stock goes to: it can not also be a site it comes from.');
        }
        if (!Access::siteAllowed($fs)) {
            fail('You are not allowed to move stock from ' . ($siteNames[$fs] ?? 'that site') . '.');
        }
    }
    if (!Access::siteAllowed($to)) {
        fail('You are not allowed to move stock to ' . ($siteNames[$to] ?? 'that site') . '.');
    }
    $date = pdate('txn_date', today());
    $lines = [];
    $looseCheck = [];   // the lines that take loose stock (crates packed from it included), for Crates::checkLoose
    $own = $ownOut($edit);
    $want = [];
    $wantLot = [];
    $used = [];         // what earlier lines packed: crate numbers and kilos of each group (v8: of each site)
    $exclude = $edit ? (int)$edit['id'] : null;
    $crated = Crates::ready() ? Crates::crateItems() : [];
    // v15: editing, a crate sent (or filled) again keeps the line it was on, so what happened to it since stays as it is
    $oldMove = [];      // crate id => [line id, site]
    $oldPack = [];      // "item@site#number" => line id
    $takenIds = [];
    if ($edit && Crates::ready()) {
        foreach (DB::all("SELECT m.crate_id, m.line_id, m.site_id FROM crate_movements m JOIN crates c ON c.id = m.crate_id
                           WHERE m.txn_id = :t AND m.kind = 'transfer' AND (c.receive_txn_id IS NULL OR c.receive_txn_id <> :t2)", ['t' => $edit['id'], 't2' => $edit['id']]) as $m) {
            $oldMove[(int)$m['crate_id']] = [(int)$m['line_id'], (int)$m['site_id']];
        }
        foreach (DB::all("SELECT c.crate_no, c.item_id, c.receive_line_id, m.site_id FROM crates c JOIN crate_movements m ON m.crate_id = c.id AND m.kind = 'pack'
                           WHERE c.receive_txn_id = :t", ['t' => $edit['id']]) as $c) {
            $oldPack[(int)$c['item_id'] . '@' . (int)$c['site_id'] . '#' . mb_strtolower((string)$c['crate_no'])] = (int)$c['receive_line_id'];
        }
    }
    $keepLine = function (?int $lineId) use (&$takenIds): ?int {
        if (!$lineId || isset($takenIds[$lineId])) {
            return null;
        }
        $takenIds[$lineId] = 1;
        return $lineId;
    };
    foreach ((array)($_POST['rows'] ?? []) as $r) {
        $iid = (int)($r['item_id'] ?? 0);
        if (!$iid) {
            continue;
        }
        // v8: each line leaves from its own site, one of the From sites
        $from = (int)($r['site_id'] ?? 0) ?: $fromSites[0];
        $code = item_cache($iid)['code'];
        if (!in_array($from, $fromSites, true)) {
            fail($code . ': it is sent from ' . ($siteNames[$from] ?? 'a site') . ', which is not one of the From sites. Choose the site on the line again.');
        }
        $at = ' at ' . ($siteNames[$from] ?? 'the source site');
        $name = item_cache($iid)['name'];
        $lotOn = Lots::on() && Lots::itemTracked($iid);
        $conv = (string)($r['convert'] ?? '');
        // Conversion: loose kilos (packs) put into new crates, one line per crate with the group's dates
        if ($conv === 'pack') {
            if (!isset($crated[$iid])) {
                fail($code . ' has no container unit (a unit marked "weight varies" in its U/M set): it can not be put into crates.');
            }
            $pk = Crates::packRows($r, $iid, $code, $from, $exclude, $date, $used);
            if (!$pk) {
                if (to_num($r['qty'] ?? 0) > 0) {
                    fail($code . ': press ' . Crates::containerName($iid) . ' on the line and type the weight of each ' . strtolower(Crates::containerName($iid, false)) . ' filled.');
                }
                continue;
            }
            // v5: the kilos leave the source in the date group they were taken from (the line's dates), and arrive at the
            // other site in the crates' dates (the group's, or the dates typed for stock that had none). v16: a crate
            // filled from two groups leaves each of them (its parts); the line carries the first
            foreach ($pk['rows'] as $c) {
                $fromGroup = Lots::split((string)($c['parts'][0][3] ?? $c['from'] ?? $pk['key'] ?? '|'));
                $line = ['id' => $keepLine($oldPack[$iid . '@' . $from . '#' . mb_strtolower((string)$c['no'])] ?? null),
                    'line_kind' => 'item', 'item_id' => $iid, 'qty' => (float)$c['qty'], 'description' => $name, 'site_id' => $from,
                    'uom_id' => $crated[$iid]['unit_id'], 'unit' => $crated[$iid]['code'], 'uom_qty' => 1, 'uom_factor' => round((float)$c['qty'], 6),
                    '_crates' => ['dir' => 'pack', 'rows' => [$c], 'from' => $fromGroup]];
                if ($lotOn) {
                    $line['production_date'] = $fromGroup[0];
                    $line['expiry_date'] = $fromGroup[1];
                }
                $lines[] = $line;
                $looseCheck[] = ['item_id' => $iid, 'qty' => (float)$c['qty'], 'site_id' => $from];
            }
            continue;
        }
        // crates already on hand go whole, keeping their numbers, heads and dates (one line per crate)
        if (isset($crated[$iid]) && trim((string)($r['crates'] ?? '')) !== '') {
            $cr = Crates::fromRow($r, $iid, 'out', true, $code, $from, $exclude, $date);
            foreach ($cr['rows'] ?? [] as $c) {
                $was = $oldMove[(int)$c['id']] ?? null;
                $line = ['id' => $was && $was[1] === $from ? $keepLine($was[0]) : null,
                    'line_kind' => 'item', 'item_id' => $iid, 'qty' => (float)$c['qty'], 'description' => $name, 'site_id' => $from,
                    'uom_id' => $crated[$iid]['unit_id'], 'unit' => $crated[$iid]['code'], 'uom_qty' => 1, 'uom_factor' => round((float)$c['qty'], 6),
                    '_crates' => ['dir' => 'move', 'rows' => [['id' => (int)$c['id']]]]];
                if ($lotOn) {
                    $line['production_date'] = $c['prod'] ?: null;
                    $line['expiry_date'] = $c['exp'] ?: null;
                }
                $lines[] = $line;
            }
            // v19: a line may send its crates and loose kilos of its date groups together (before, the loose kilos typed
            // on a line that also had crates were dropped without a word)
            if (!($lotOn && isset($r['lots']) && is_array($r['lots']) && array_filter($r['lots'], fn($v) => to_num($v) > 0))) {
                continue;
            }
        }
        // an item with production and expiry dates is sent date group by date group (the sub-form under its line)
        if ($lotOn && isset($r['lots']) && is_array($r['lots'])) {
            foreach ($r['lots'] as $key => $q) {
                $q = round(to_num($q), 4);
                if ($q <= 0) {
                    continue;
                }
                [$prod, $exp] = Lots::split((string)$key);
                $k = $iid . '@' . $from . '#' . Lots::key($prod, $exp);
                $wantLot[$k] = round(($wantLot[$k] ?? 0.0) + $q, 4);
                // v5: loose stock only for an item kept in crates (its crates go by the crate)
                $have = isset($crated[$iid]) ? Lots::looseQty($iid, $from, $prod, $exp, $exclude) : Lots::qty($iid, $from, $prod, $exp, $exclude);
                if ($wantLot[$k] > $have + 0.00005) {
                    // v19: say when the rest of the group is in crates (the Inventory Center counts it; it goes by the crate)
                    $inCrates = isset($crated[$iid]) ? round(Lots::qty($iid, $from, $prod, $exp, $exclude) - $have, 4) : 0.0;
                    fail($code . ': only ' . qty(max(0, $have)) . ($inCrates > Crates::EPS ? ' loose' : '') . ' left with ' . Lots::label($prod, $exp) . $at . '.'
                        . ($inCrates > Crates::EPS ? ' The other ' . qty($inCrates) . ' ' . Crates::baseUnit($iid) . ' of this date group are in '
                            . strtolower(Crates::containerName($iid, true)) . ': press ' . Crates::containerName($iid, true) . ' on the line to send them whole, with the loose kilos.'
                            : ' Send at most that from this date group, and the rest from another.'));
                }
                $lineId = (int)($r['lot_ids'][$key] ?? 0);
                $line = ['id' => $keepLine($lineId ?: null), 'line_kind' => 'item', 'item_id' => $iid, 'qty' => $q, 'description' => $name, 'site_id' => $from,
                    'production_date' => $prod, 'expiry_date' => $exp];
                $lines[] = $line;
                $looseCheck[] = $line;
            }
            continue;
        }
        $q = to_num($r['qty'] ?? 0);
        if ($q <= 0) {
            continue;
        }
        $want[$from][$iid] = ($want[$from][$iid] ?? 0.0) + $q;
        $avail = Stock::onHand($iid, $from) + ($own[$from][$iid] ?? 0.0);
        if ($want[$from][$iid] > $avail + 0.00001 && Settings::get('allow_negative_stock') !== '1') {
            fail('Not enough stock of ' . $code . $at . ' (' . qty($avail) . ').');
        }
        $line = ['id' => $keepLine((int)($r['id'] ?? 0) ?: null), 'line_kind' => 'item', 'item_id' => $iid, 'qty' => $q, 'description' => $name, 'site_id' => $from];
        if ($lotOn) {
            $line += Lots::fromRow($r, $iid, 'out', false, $code);
            if ($line['production_date'] || $line['expiry_date']) {
                Lots::checkOut($iid, $from, $line['production_date'], $line['expiry_date'], $q, $code, $exclude, false, isset($crated[$iid]));
            }
        }
        $lines[] = $line;
        $looseCheck[] = $line;
    }
    $lines = array_map(function ($l) {
        if (empty($l['id'])) {
            unset($l['id']);
        }
        return $l;
    }, $lines);
    if (!$lines) {
        fail('Enter at least one item and quantity.');
    }
    // loose stock sent as it is, and loose stock put into crates, both come out of the loose stock of the line's site
    Crates::checkLoose($looseCheck, null, $exclude, 'dispatch');
    // the dispatch's own site: the site of its first line (v8: the others are on their lines)
    $h = ['txn_date' => $date, 'site_id' => (int)$lines[0]['site_id'], 'site2_id' => $to, 'memo' => p('memo') ?: null, 'status' => 'open'];
    if ($edit) {
        $id = Txn::save($type, $h, $lines, (int)$edit['id'], ['reason' => trim((string)p('reason')) ?: null]);
        DispatchRequests::linkDispatch($id, null, $to, $date);
        // v15: what it sends now in crates (and sacks), counted apart
        $sent = [];
        foreach (DB::all("SELECT c.item_id FROM crate_movements m JOIN crates c ON c.id = m.crate_id WHERE m.txn_id = :t AND m.kind = 'transfer'", ['t' => $id]) as $cm) {
            $w = Crates::word((int)$cm['item_id']);
            $sent[$w] = ($sent[$w] ?? 0) + 1;
        }
        flash('success', Txn::ref(Txn::load($id)) . ' updated. Stock at both sites follows the new quantities'
            . ($sent ? '; it sends ' . Crates::wordsText($sent) . ' to ' . ($siteNames[$to] ?? 'the To site') : '') . '.');
        redirect(url($pageKey, ['a' => 'view', 'id' => $id]));
    }
    $id = Txn::save($type, $h, $lines);
    // v12: the request it serves: the one it was prepared from, else the request of the To site for the date
    $reqId = DispatchRequests::linkDispatch($id, pint('request_id'), $to, $date);
    // v14: what was packed from loose stock, crates and sacks counted apart
    $packedBy = [];
    foreach (DB::all("SELECT c.item_id FROM crate_movements m JOIN crates c ON c.id = m.crate_id WHERE m.txn_id = :t AND m.kind = 'pack'", ['t' => $id]) as $pk) {
        $w = Crates::word((int)$pk['item_id']);
        $packedBy[$w] = ($packedBy[$w] ?? 0) + 1;
    }
    $packed = array_sum($packedBy);
    $packedText = implode(' and ', array_map(fn($w, $n) => $n . ' ' . strtolower($n === 1 ? $w : Crates::containerPlural($w)), array_keys($packedBy), $packedBy));
    $n = count(array_unique(array_column($lines, 'site_id')));
    flash('success', 'Dispatch ' . Txn::load($id)['txn_no'] . ' recorded' . ($n > 1 ? ', from ' . $n . ' sites to ' . ($siteNames[$to] ?? 'one site') : '') . '.'
        . ($packed ? ' ' . ucfirst($packedText) . ($packed === 1 ? ' was' : ' were') . ' packed from loose stock and sent with it.' : '')
        . ' Print it on the POS printer from the dispatch.'
        . ($reqId ? ' It is recorded against request ' . (string)DB::value('SELECT request_no FROM dispatch_requests WHERE id = :r', ['r' => $reqId]) . '.' : ''));
    redirect_after_save(url($pageKey, ['a' => 'new']), url($pageKey, ['a' => 'view', 'id' => $id]));
});

// v12: a dispatch prepared from a DSP's allocated request (Prepare dispatch): its lines, warehouses and To site
$fromReq = null;
if (!$edit && DispatchRequests::ready()) {
    $rid = is_post() ? (pint('request_id') ?? 0) : (gint('request') ?? 0);
    $fromReq = $rid ? DispatchRequests::load($rid) : null;
    if ($fromReq && ($fromReq['status'] === 'cancelled' || !Access::siteAllowed($fromReq['site_id']))) {
        $fromReq = null;
    }
}
$prefill = $fromReq && !is_post() ? DispatchRequests::prefill($fromReq) : null;
if ($prefill) {
    foreach ($prefill['rows'] as $pr) {
        if (!isset($items[(int)$pr['item_id']]) && ($it = item_cache((int)$pr['item_id']))) {
            $items[(int)$it['id']] = $it['code'] . ' ' . $it['name'];
        }
    }
}

$lotOn = Lots::on();
$lotTracked = $lotOn ? Lots::trackedIds(array_keys($items)) : [];
// v8: the sites the stock comes from (as sent back, the sites of the lines of the dispatch edited, or the first site)
if (is_post()) {
    $fromSites = array_values(array_filter($postedFrom(), fn($x) => isset($sites[$x])));
} elseif ($edit) {
    $fromSites = [];
    foreach ($editLines as $l) {
        $fromSites[] = $lineSite($l, $edit);
    }
    $fromSites = array_values(array_unique(array_merge($fromSites ?: [(int)$edit['site_id']])));
} elseif ($prefill && $prefill['from']) {
    $fromSites = array_values(array_filter($prefill['from'], fn($x) => isset($sites[$x])));
} else {
    $fromSites = gint('site_id') && isset($sites[gint('site_id')]) ? [gint('site_id')] : [];
}
if (!$fromSites && $sites) {
    $fromSites = [(int)array_key_first($sites)];
}
if (is_post()) {
    $rows = array_values((array)($_POST['rows'] ?? []));
} elseif ($edit) {
    $rows = [];
    $byItem = [];
    // v15: the crates the dispatch sent whole, and the crates it filled from loose stock, by the line they are on
    $movedOn = [];
    $packedOn = [];
    if (Crates::ready()) {
        foreach (array_unique(array_map(fn($l) => $lineSite($l, $edit), $editLines)) as $ls) {
            foreach (Crates::movedBy((int)$edit['id'], (int)$ls) as $c) {
                $movedOn[(int)$c['move_line_id']][] = $c;
            }
        }
        foreach (DB::all('SELECT * FROM crates WHERE receive_txn_id = :t ORDER BY id', ['t' => $edit['id']]) as $c) {
            $packedOn[(int)$c['receive_line_id']][] = $c;
        }
    }
    // v16: a crate may have been filled from two groups (two expiry dates). The crates that share a group were packed on
    // one line, from the groups ticked together: they come back on one line with those groups ticked, so the window fills
    // them again the same way (the earliest expiry first). The kilos of a group without dates go with the dates typed for it.
    $packFrom = [];     // crate id => [group node, ...]
    $packNode = [];     // group node => [group key, typed production date, typed expiry date]
    foreach ($editLines as $l) {
        foreach ($packedOn[(int)$l['id']] ?? [] as $c) {
            $iid = (int)$l['item_id'];
            $base = $iid . '@' . $lineSite($l, $edit) . '@';
            $lineKey = isset($lotTracked[$iid]) ? Lots::key($l['production_date'] ?: null, $l['expiry_date'] ?: null) : Lots::key(null, null);
            $nodes = [];
            foreach (Crates::parts($c) as $pt) {
                $k = isset($lotTracked[$iid]) ? (string)($pt[3] ?? $lineKey) : Lots::key(null, null);
                if ($k === '') {
                    $k = $lineKey;
                }
                $undated = $k === Lots::key(null, null);
                $node = $base . $k . ($undated ? '#' . ($pt[0] ?? '') . '#' . ($pt[1] ?? '') : '');
                $packNode[$node] = [$k, $undated ? (string)($pt[0] ?? '') : '', $undated ? (string)($pt[1] ?? '') : ''];
                $nodes[$node] = 1;
            }
            $packFrom[(int)$c['id']] = array_keys($nodes);
        }
    }
    $packTop = [];
    $packRoot = function (string $n) use (&$packTop) {
        while (($packTop[$n] ?? $n) !== $n) {
            $n = $packTop[$n];
        }
        return $n;
    };
    foreach ($packFrom as $nodes) {
        $r0 = $packRoot($nodes[0]);
        foreach (array_slice($nodes, 1) as $n) {
            $r = $packRoot($n);
            if ($r !== $r0) {
                $packTop[$r] = $r0;
            }
        }
    }
    $packSet = [];      // root node => the group keys, the earliest expiry first, and the dates typed for stock without dates
    foreach ($packNode as $n => $info) {
        $packSet[$packRoot($n)][] = $info;
    }
    foreach ($packSet as &$set) {
        usort($set, function ($a, $b) {
            [$pa, $ea] = Lots::split($a[0]);
            [$pb, $eb] = Lots::split($b[0]);
            return [$ea === null, (string)$ea, $pa === null, (string)$pa] <=> [$eb === null, (string)$eb, $pb === null, (string)$pb];
        });
        $typed = array_values(array_filter($set, fn($x) => $x[0] === Lots::key(null, null)));
        $set = ['keys' => array_values(array_unique(array_map(fn($x) => $x[0], $set))), 'prod' => $typed[0][1] ?? '', 'exp' => $typed[0][2] ?? ''];
    }
    unset($set);
    $crateRow = [];     // group key => index of the form row that holds the crates
    foreach ($editLines as $l) {
        $iid = (int)$l['item_id'];
        $ls = $lineSite($l, $edit);
        if (isset($movedOn[(int)$l['id']])) {
            // crates sent whole: one form line per item and site, its crates ticked in the window
            $gk = 'move@' . $iid . '@' . $ls;
            if (!isset($crateRow[$gk])) {
                $crateRow[$gk] = count($rows);
                $rows[] = ['item_id' => $iid, 'site_id' => $ls, 'qty' => '', 'convert' => '', 'crates' => []];
            }
            foreach ($movedOn[(int)$l['id']] as $c) {
                $rows[$crateRow[$gk]]['crates'][] = ['id' => (int)$c['id'], 'qty' => round((float)$c['qty_left'], 4), 'no' => (string)$c['crate_no']];
            }
            continue;
        }
        if (isset($packedOn[(int)$l['id']])) {
            // crates filled from loose stock: one form line per item, site and the groups the kilos came from (v16: the
            // groups ticked together, when a crate took kilos of two of them)
            foreach ($packedOn[(int)$l['id']] as $c) {
                $root = $packRoot($packFrom[(int)$c['id']][0]);
                $set = $packSet[$root];
                $gk = 'pack@' . $root;
                if (!isset($crateRow[$gk])) {
                    $crateRow[$gk] = count($rows);
                    $labels = array_map(function ($k) {
                        [$kp, $ke] = Lots::split($k);
                        return $kp || $ke ? Lots::label($kp, $ke) : 'No production or expiry date';
                    }, $set['keys']);
                    $rows[] = ['item_id' => $iid, 'site_id' => $ls, 'qty' => '', 'convert' => 'pack', 'crates' => [], 'pack_lot' => implode(',', $set['keys']),
                        'pack_prod' => $set['prod'], 'pack_exp' => $set['exp'], 'pack_label' => implode(' and ', $labels)];
                }
                $rows[$crateRow[$gk]]['crates'][] = ['no' => (string)$c['crate_no'], 'pcs' => (float)$c['pcs'], 'qty' => round((float)$c['qty_in'], 4), '_id' => (int)$c['id']];
            }
            continue;
        }
        if (!isset($lotTracked[$iid])) {
            $rows[] = ['id' => $l['id'], 'item_id' => $iid, 'site_id' => $ls, 'qty' => rtrim(rtrim(number_format((float)$l['qty'], 4, '.', ''), '0'), '.')];
            continue;
        }
        // an item with dates: one line per item and site, its date groups under it
        $bk = $iid . '@' . $ls;
        if (!isset($byItem[$bk])) {
            $byItem[$bk] = count($rows);
            $rows[] = ['item_id' => $iid, 'site_id' => $ls, 'qty' => '', 'lots' => [], 'lot_ids' => []];
        }
        $k = $byItem[$bk];
        $took = DB::all('SELECT production_date AS p, expiry_date AS e, -SUM(qty) AS q FROM inventory_movements WHERE txn_line_id = :l AND site_id = :s AND qty < 0
                          GROUP BY production_date, expiry_date', ['l' => $l['id'], 's' => $ls]);
        if (!$took) {
            $took = [['p' => $l['production_date'] ?? null, 'e' => $l['expiry_date'] ?? null, 'q' => $l['qty']]];
        }
        foreach ($took as $g) {
            $key = Lots::key($g['p'] ?: null, $g['e'] ?: null);
            $rows[$k]['lots'][$key] = round(($rows[$k]['lots'][$key] ?? 0.0) + (float)$g['q'], 4);
            $rows[$k]['lot_ids'][$key] ??= (int)$l['id'];
        }
    }
    // v19: crates sent whole and loose kilos of the date groups of the same item and site come back on one line, as
    // they were typed (the line sends both)
    $merged = false;
    foreach ($byItem as $bk => $li) {
        $ci = $crateRow['move@' . $bk] ?? null;
        if ($ci === null) {
            continue;
        }
        $rows[$ci]['lots'] = $rows[$li]['lots'];
        $rows[$ci]['lot_ids'] = $rows[$li]['lot_ids'];
        $rows[$li] = null;
        $merged = true;
    }
    if ($merged) {
        $rows = array_values(array_filter($rows, fn($r) => $r !== null));
    }
    // the crates as the window keeps them (JSON on the line)
    foreach ($rows as &$er) {
        if (isset($er['crates']) && is_array($er['crates'])) {
            if (($er['convert'] ?? '') === 'pack') {
                // v16: the crates in the order they were filled, so the groups fill them again the same way
                usort($er['crates'], fn($a, $b) => ($a['_id'] ?? 0) <=> ($b['_id'] ?? 0));
                $er['crates'] = array_map(function ($c) {
                    unset($c['_id']);
                    return $c;
                }, $er['crates']);
            }
            $er['crates'] = $er['crates'] ? json_encode($er['crates']) : '';
        }
    }
    unset($er);
} elseif ($prefill) {
    $rows = array_values(array_filter($prefill['rows'], fn($r) => in_array((int)$r['site_id'], $fromSites, true)));
} else {
    $rows = gint('item_id') ? [['item_id' => gint('item_id'), 'qty' => '']] : [];
}
$rows = $rows ?: [['item_id' => '', 'qty' => ''], ['item_id' => '', 'qty' => ''], ['item_id' => '', 'qty' => '']];
$siteOfRow = fn(array $r): int => in_array((int)($r['site_id'] ?? 0), $fromSites, true) ? (int)$r['site_id'] : $fromSites[0];
$ownNow = $ownOut($edit);
// the date groups of each line's item at the line's site
$lotGroups = [];
if ($lotTracked) {
    $bySite = [];
    foreach ($rows as $r) {
        if (!empty($r['item_id'])) {
            $bySite[$siteOfRow($r)][] = (int)$r['item_id'];
        }
    }
    foreach ($bySite as $sid => $ids) {
        $lotGroups[$sid] = Lots::forItems(array_values(array_unique($ids)), (int)$sid, $edit ? (int)$edit['id'] : null, true);
    }
}
$crateItems = Crates::ready() ? Crates::crateItems(array_keys($items)) : [];
$crateOn = (bool)$crateItems;
$units = stockmove_units(array_keys($items));
$colCount = 4 + ($lotTracked ? 1 : 0) + ($crateOn ? 2 : 0);
$fromOptions = array_intersect_key($sites, array_flip($fromSites));
$fromOptions = array_replace(array_flip($fromSites), $fromOptions);

/** The Conversion cell of a line: "As kept" or "Kilos to Crates" for an item kept in crates */
$convCell = function (array $r, string $i) use ($crateItems, $units): string {
    $iid = (int)($r['item_id'] ?? 0);
    $on = $iid && isset($crateItems[$iid]);
    $v = $on ? (string)($r['convert'] ?? '') : '';
    $label = $on ? ($units[$iid]['conv'] ?? 'Kilos to Crates') : 'Kilos to Crates';
    return '<td class="ds-conv-cell"><select class="form-select form-select-sm ds-conv" name="rows[' . h($i) . '][convert]" aria-label="Conversion"' . ($on ? '' : ' disabled') . '>'
        . '<option value=""' . ($v === '' ? ' selected' : '') . '>As kept</option>'
        . '<option value="pack"' . ($v === 'pack' ? ' selected' : '') . '>' . h($label) . '</option></select></td>';
};
/** The Crates cell of a line: the crates sent whole, or the crates packed (hidden fields), and the button */
$crateCell = function (array $r, string $i) use ($crateItems): string {
    $iid = (int)($r['item_id'] ?? 0);
    $on = $iid && isset($crateItems[$iid]);
    $n = 'rows[' . h($i) . ']';
    return '<td class="tr-crates-cell"><input type="hidden" name="' . $n . '[crates]" value="' . h($on ? (string)($r['crates'] ?? '') : '') . '" data-tr-crates' . (($r['convert'] ?? '') === 'pack' ? ' data-pack-crates' : '') . '>'
        . '<input type="hidden" name="' . $n . '[pack_lot]" value="' . h((string)($r['pack_lot'] ?? '')) . '" data-pack-lot' . (!empty($r['pack_label']) ? ' data-label="' . h((string)$r['pack_label']) . '"' : '') . '>'
        . '<input type="hidden" name="' . $n . '[pack_prod]" value="' . h((string)($r['pack_prod'] ?? '')) . '" data-pack-prod>'
        . '<input type="hidden" name="' . $n . '[pack_exp]" value="' . h((string)($r['pack_exp'] ?? '')) . '" data-pack-exp>'
        . '<button type="button" class="btn btn-sm crate-btn" data-tr-crate-open' . ($on ? '' : ' disabled') . ' title="Choose the crates sent, or fill crates from loose stock">'
        . '<i class="bi bi-boxes"></i><span data-crate-label>Crates</span></button></td>';
};
/** v8: the From site of a line, under its item: the site's marker and the site, one of the From sites (shown when there are two or more) */
$sitePick = function (array $r, string $i) use ($fromOptions, $siteOfRow): string {
    $sid = $siteOfRow($r);
    return '<div class="ds-site-pick"><span class="site-mark ' . SiteMark::cls($sid) . '" data-ds-mark aria-hidden="true"></span>'
        . '<select class="form-select form-select-sm ds-site" name="rows[' . h($i) . '][site_id]" data-no-combo aria-label="From site">' . options($fromOptions, $sid) . '</select></div>';
};
$lotBox = function (array $r, string $i) use ($lotTracked, $lotGroups, $colCount, $siteOfRow): string {
    $iid = (int)($r['item_id'] ?? 0);
    $on = $iid && isset($lotTracked[$iid]);
    $html = '<tr class="tr-lots"' . ($on ? '' : ' hidden') . '><td colspan="' . $colCount . '"><div class="tr-lotbox">';
    if ($on) {
        $html .= tr_lot_table($lotGroups[$siteOfRow($r)][$iid] ?? [], (array)($r['lots'] ?? []), (array)($r['lot_ids'] ?? []), $i);
    }
    return $html . '</div></td></tr>';
};
/** One line of the grid */
$lineRow = function (array $r, string $i) use ($items, $lotTracked, $lotGroups, $crateOn, $convCell, $crateCell, $sitePick, $units, $siteOfRow): string {
    $iid = (int)($r['item_id'] ?? 0);
    $dated = $iid && isset($lotTracked[$iid]);
    $sum = $dated ? array_sum(array_map('to_num', (array)($r['lots'] ?? []))) : 0.0;
    $qty = $dated ? ($sum > 0 ? rtrim(rtrim(number_format($sum, 4, '.', ''), '0'), '.') : '') : (string)($r['qty'] ?? '');
    $unit = $iid ? (string)($units[$iid]['base'] ?? '') : '';
    return '<tr class="tr-main' . ($dated ? ' has-lots' : '') . '"><td>' . (!empty($r['id']) ? '<input type="hidden" name="rows[' . h($i) . '][id]" value="' . (int)$r['id'] . '">' : '')
        . '<select class="form-select form-select-sm tr-item" data-f="item_id" name="rows[' . h($i) . '][item_id]" aria-label="Item">' . options($items, $iid ?: null, '') . '</select>'
        . $sitePick($r, $i) . '</td>'
        . '<td class="num tr-avail" data-label="On hand at source"></td>'
        . ($lotTracked ? '<td class="tr-lotsum" data-label="Production / expiry date">' . ($dated ? tr_lot_summary($lotGroups[$siteOfRow($r)][$iid] ?? []) : '') . '</td>' : '')
        . ($crateOn ? $convCell($r, $i) : '')
        . '<td class="ds-qty-cell"><div class="input-group input-group-sm qty-unit-group"><input class="form-control text-end tr-qty" name="rows[' . h($i) . '][qty]" value="' . h($qty) . '" inputmode="decimal" placeholder="Qty to dispatch" aria-label="Quantity to dispatch"'
        . ($dated ? ' readonly tabindex="-1" title="The total of the date groups below"' : '') . '><span class="input-group-text tr-unit">' . h($unit !== '' ? $unit : 'unit') . '</span></div></td>'
        . ($crateOn ? $crateCell($r, $i) : '')
        . '<td class="grid-acts"><button type="button" class="btn btn-sm btn-link p-0 grid-ins tr-ins" title="Insert a line above this one" aria-label="Insert a line above"><i class="bi bi-plus-square"></i></button>'
        . '<button type="button" class="btn btn-sm btn-link text-danger p-0 tr-del" aria-label="Remove the line"><i class="bi bi-x-lg"></i></button></td></tr>';
};

layout_start($edit ? 'Edit Inventory Dispatch ' . $edit['txn_no'] : 'Dispatch Inventory', ['js' => ['js/qtytip.js'], 'actions' => $edit
    ? btn_link(Txn::url($edit), 'Cancel', 'btn-outline-secondary')
    : btn_link(url($pageKey), 'Dispatch list') . ' ' . page_link('inv.transfers', ['a' => 'new'], 'Transfer Inventory', 'btn-outline-secondary', 'arrow-left-right', 'create')]);
$config = [
    'lookup' => url('api.lookup', ['what' => 'stock']), 'siteStock' => url('api.lookup', ['what' => 'site_stock']), 'cratesUrl' => url('api.crates'), 'lotsUrl' => $lotTracked ? url('api.lots') : '',
    'own' => (object)array_map(fn($x) => (object)$x, $ownNow), 'txn' => $edit ? (int)$edit['id'] : null,
    'crates' => (object)$crateItems, 'units' => (object)$units, 'dated' => (object)array_map(fn() => 1, $lotTracked),
    'marks' => (object)SiteMark::map(array_keys($siteNames)), 'sites' => (object)$siteNames,
];
$fromText = function (array $ids) use ($siteNames): string {
    $names = array_map(fn($x) => $siteNames[$x] ?? '', $ids);
    return count($names) <= 2 ? implode(' and ', $names) : $names[0] . ' and ' . (count($names) - 1) . ' more';
};
$toValue = (string)fv('site2_id', $edit);
$memoValue = fv('memo', $edit);
if ($fromReq && !is_post()) {
    $toValue = (string)$fromReq['site_id'];
    $memoValue = 'Request ' . $fromReq['request_no'] . ', ' . $fromReq['label'];
}
?>
<?php if ($edit): ?>
<div class="ds-editnote"><i class="bi bi-pencil-square" aria-hidden="true"></i><p><strong>Editing <?= h($edit['txn_no']) ?>.</strong> Saving sends the stock again: what this dispatch moved goes back to the sites it left, then the new lines leave their sites and arrive at the destination.
  <?php if (Crates::ready() && DB::value("SELECT 1 FROM crate_movements WHERE txn_id = :t AND kind IN ('transfer', 'pack') LIMIT 1", ['t' => $edit['id']])): ?>
  Crates kept as they are stay where they are, even when the To site has sold from them since; crates taken off go back to the site they left (crates filled from loose stock become loose stock again), and crates added are sent.
  <?php endif; ?></p></div>
<?php endif; ?>
<?php if (!$edit && !$fromReq): ?><?= $waitingPanel() ?><?php endif; ?>
<?php if ($fromReq): $fromDisp = DispatchRequests::hasDispatch($fromReq['id']); ?>
<section class="card ds-fromreq no-print">
  <div class="ds-fromreq-main">
    <i class="bi bi-clipboard-check" aria-hidden="true"></i>
    <div><strong>Preparing <?= safe_link('inv.dispatch_requests', ['a' => 'view', 'id' => $fromReq['id']], $fromReq['request_no']) ?> for <?= h($fromReq['label']) ?></strong>
      <span><?= $fromDisp ? 'What its allocation still has to send (part of it is already dispatched).' : 'Its allocation, from Dispatch Allocation' . ($fromReq['allocated_name'] ? ' by ' . h($fromReq['allocated_name']) : '') . '.' ?>
        The oldest crates of each warehouse are picked: check them and the quantities, then Record dispatch.</span></div>
  </div>
  <?php if ($prefill && $prefill['short']): ?><ul class="ds-fromreq-short"><?php foreach ($prefill['short'] as $sh): ?><li><?= h($sh) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($prefill && !$prefill['rows']): ?><p class="ds-fromreq-none">Nothing is left to send on this request: its allocation has been dispatched, or the warehouses no longer have the stock.</p><?php endif; ?>
</section>
<?php endif; ?>
<form method="post" id="dsForm"><?= csrf_field() ?><?= negative_stock_fields() ?><?php if ($fromReq): ?><input type="hidden" name="request_id" value="<?= (int)$fromReq['id'] ?>"><?php endif; ?>
<div class="card mb-3"><div class="card-body row g-2">
  <?= input_field('txn_date', 'Date', fv('txn_date', $edit, today()), ['type' => 'date', 'class' => 'col-6 col-md-2']) ?>
  <div class="col-6 col-md-3">
    <label class="form-label" id="dsFromLabel">From sites</label>
    <div class="dropdown ds-sites" data-ds-sites>
      <button type="button" class="form-select form-select-sm ds-sites-btn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-labelledby="dsFromLabel" id="dsFromBtn">
        <span class="ds-sites-marks" data-ds-sites-marks><?php foreach ($fromSites as $fs): ?><?= SiteMark::html($fs) ?><?php endforeach; ?></span>
        <span class="ds-sites-text" data-ds-sites-text><?= h($fromText($fromSites)) ?></span>
      </button>
      <div class="dropdown-menu ds-sites-menu" aria-labelledby="dsFromBtn">
        <div class="ds-sites-head">Send stock from</div>
        <?php foreach ($sites as $sid => $sn): ?>
        <label class="ds-site-opt<?= (string)$sid === $toValue ? ' is-to' : '' ?>">
          <input class="form-check-input" type="checkbox" name="from_sites[]" value="<?= (int)$sid ?>"<?= in_array((int)$sid, $fromSites, true) ? ' checked' : '' ?><?= (string)$sid === $toValue ? ' disabled' : '' ?>>
          <?= SiteMark::html((int)$sid) ?><span class="ds-site-name"><?= h($sn) ?></span><span class="ds-site-note"><?= (string)$sid === $toValue ? 'the To site' : '' ?></span>
        </label>
        <?php endforeach; ?>
        <div class="ds-sites-foot"><button type="button" class="btn btn-sm btn-link" data-ds-sites-all>All sites</button><button type="button" class="btn btn-sm btn-link" data-ds-sites-first>Only the first</button></div>
      </div>
    </div>
  </div>
  <?= select_field('site2_id', 'To site (van or outlet)', Lookup::sites(false), $toValue, ['class' => 'col-md-3', 'blank' => '— choose —', 'extra' => 'id="toSite"']) ?>
  <?= input_field('memo', 'Memo', $memoValue, ['class' => Classes::ready() ? 'col-md-2' : 'col-md-4']) ?>
  <?= Classes::field(fv('class_id', $edit), 'col-md-2') ?>
  <?php if ($edit): ?><?= input_field('reason', 'Reason for the change', fv('reason'), ['class' => 'col-12', 'extra' => 'maxlength="255" placeholder="Recorded in the audit trail"']) ?><?php endif; ?>
</div></div>

<section class="card mb-3 ds-stock" id="dsStock" aria-labelledby="dsStockTitle">
  <div class="ds-stock-head">
    <div class="ds-stock-title">
      <h2 id="dsStockTitle">Stock at the sites</h2>
      <div class="ds-stock-legend" data-ds-legend role="group" aria-label="Show the stock of"></div>
    </div>
    <div class="ds-stock-tools">
      <div class="ds-stock-search"><i class="bi bi-search" aria-hidden="true"></i><input type="search" class="form-control form-control-sm" placeholder="Filter by item code or name" aria-label="Filter the stock by item code or name" data-ds-filter></div>
      <button type="button" class="btn btn-sm btn-outline-secondary ds-stock-toggle" data-ds-stock-toggle aria-expanded="true" aria-controls="dsStockBody"><i class="bi bi-chevron-up"></i><span>Hide</span></button>
    </div>
  </div>
  <div class="ds-stock-body" id="dsStockBody" data-ds-stock-body>
    <div class="ds-stock-empty text-muted small">Loading the stock…</div>
  </div>
</section>

<div class="card card-body mb-3 ds-lines">
  <div class="table-responsive"><table class="table table-sm tr-table ds-table<?= $crateOn ? ' tr-has-crates' : '' ?><?= count($fromSites) > 1 ? ' ds-many' : '' ?>" id="dsTable">
    <thead><tr><th>Item<span class="ds-site-h"> and the site it comes from</span></th><th class="num">On hand at source</th><?= $lotTracked ? '<th class="tr-lotsum-h">Production / expiry date</th>' : '' ?><?= $crateOn ? '<th>Conversion</th>' : '' ?><th class="num">Qty to dispatch</th><?= $crateOn ? '<th>' . h(Crates::kindsLabel()) . '</th>' : '' ?><th></th></tr></thead><tbody>
  <?php foreach ($rows as $i => $r): ?>
    <?= $lineRow($r, (string)$i) ?>
    <?= $lotTracked ? $lotBox($r, (string)$i) : '' ?>
  <?php endforeach; ?>
  </tbody></table></div>
  <template id="dsTpl"><?= $lineRow([], '__i__') ?><?= $lotTracked ? '<tr class="tr-lots" hidden><td colspan="' . $colCount . '"><div class="tr-lotbox"></div></td></tr>' : '' ?></template>
  <div class="grid-add"><?php foreach ([1 => 'Add line', 5 => 'Add 5 lines', 10 => 'Add 10 lines'] as $n => $lbl): ?><button type="button" class="btn btn-sm btn-outline-secondary tr-add" data-count="<?= $n ?>"><i class="bi bi-plus"></i> <?= h($lbl) ?></button><?php endforeach; ?></div>
  <div class="ds-total" aria-live="polite">
    <div class="ds-total-sites" data-ds-total-sites></div>
    <div class="ds-total-all"><span>Total to dispatch</span><strong data-ds-total></strong></div>
  </div>
</div>
<?php if ($edit): ?>
  <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary"><i class="bi bi-check2"></i> Save changes</button><?= btn_link(Txn::url($edit), 'Cancel', 'btn-outline-secondary') ?></div>
<?php else: ?>
<?= save_buttons('Record dispatch', url($pageKey), Access::can($pageKey, 'create')) ?>
<?php endif; ?>
<div class="ds-help small text-muted mt-3">
  <p class="mb-1"><i class="bi bi-diagram-3"></i> <strong>From many sites</strong>: tick each site in <strong>From sites</strong>, then choose the site on each line, or press <strong>Add</strong> beside a row of <strong>Stock at the sites</strong>. Everything goes to the one To site.</p>
  <?php if ($crateOn): ?>
  <p class="mb-1"><i class="bi bi-boxes"></i> <strong>Crates on hand</strong> go whole: press <strong>Crates</strong> and tick them, or type the figure the scale shows in <strong>Find figure</strong> (1330 for 13.30 kg) and press Enter to take the crate with that weight.</p>
  <p class="mb-0"><i class="bi bi-box-arrow-in-down"></i> <strong>Loose stock into crates</strong>: choose <strong>Kilos to Crates</strong> under Conversion (the crate window opens; <strong>Fill crates</strong> opens it again), tick the production / expiry group and type each crate's dispatch figure. The crates are numbered on from the last one and take the group's dates. Tick two groups to fill crates from both: the crate in which the earlier expiry runs out holds both dates.</p>
  <?php endif; ?>
</div>
</form>
<script type="application/json" id="dsConfig"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?= $crateOn ? crates_script_tag() : '' ?>
<script src="<?= h(asset('js/dispatch.js')) ?>" defer></script>
<?php
layout_end();
