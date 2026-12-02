<?php
declare(strict_types=1);

/**
 * v43: the production / expiry date groups of items at a site, for the transaction forms (the choice of date group on
 * a line) and the POS. GET item_ids=1,2,3 & site_id=N [& exclude=txn id]. Any logged-in user: it shows quantities
 * only, as the forms already do. v19: & split=1 gives every group with all its stock, and for an item kept in crates
 * its loose part and what its crates hold (Dispatch and Transfer Inventory).
 */
header('Cache-Control: no-store');
$ids = array_values(array_filter(array_map('intval', explode(',', (string)g('item_ids'))), fn($v) => $v > 0));
$siteId = (int)g('site_id');
if (!$ids || !$siteId || !Lots::on()) {
    json_out(['on' => Lots::on(), 'groups' => (object)[]]);
}
if (!Access::siteAllowed($siteId)) {
    json_out(['error' => 'You may not see the stock of that site.'], 403);
}
$exclude = (int)g('exclude') ?: null;
$ids = array_slice($ids, 0, 200);
if (g('split') === '1') {
    // v19 (Dispatch and Transfer Inventory): every date group with all its stock, as the Inventory Center counts it, and for an item
    // kept in crates what its open crates hold of it ('crated', 'crates': how many) and what is loose ('loose': what a
    // line with no crate may take). A group held only in crates is listed too.
    $full = Lots::forItems($ids, $siteId, $exclude);
    $looseOf = [];
    $crateItems = Crates::ready() ? Crates::crateItems($ids) : [];
    foreach (Lots::forItems(array_keys($crateItems), $siteId, $exclude, true) as $iid => $list) {
        foreach ($list as $g) {
            $looseOf[$iid][$g['key']] = (float)$g['qty'];
        }
    }
    $count = [];
    foreach (array_keys($crateItems) as $iid) {
        foreach (Crates::open((int)$iid, $siteId, $exclude) as $c) {
            foreach (array_unique(array_map(fn($pl) => Lots::key($pl[0] ?: null, $pl[1] ?: null), Crates::partsLeft($c))) as $k) {
                $count[$iid][$k] = ($count[$iid][$k] ?? 0) + 1;
            }
        }
    }
    foreach ($full as $iid => &$list) {
        foreach ($list as &$g) {
            $g['text'] = Lots::pickText($g);
            if (isset($crateItems[$iid])) {
                $g['loose'] = round(min((float)$g['qty'], (float)($looseOf[$iid][$g['key']] ?? 0.0)), 4);
                $g['crated'] = round(max(0.0, (float)$g['qty'] - $g['loose']), 4);
                $g['crates'] = (int)($count[$iid][$g['key']] ?? 0);
            }
        }
        unset($g);
    }
    unset($list);
    json_out(['on' => true, 'split' => true, 'groups' => (object)$full]);
}
// v5: an item kept in crates offers the loose stock of each date group (its crates are chosen by the crate)
$groups = Lots::forItems($ids, $siteId, $exclude, g('all') !== '1');
foreach ($groups as &$list) {
    foreach ($list as &$g) {
        $g['text'] = Lots::pickText($g);
    }
    unset($g);
}
unset($list);
json_out(['on' => true, 'groups' => (object)$groups]);

