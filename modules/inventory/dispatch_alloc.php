<?php
declare(strict_types=1);

/**
 * v12: Inventory > Dispatch Allocation, the dispatch form.
 *
 * Every request of a date side by side: for each DSP, what it asked for (the column under its name) and how much of
 * it each warehouse gives (the columns after it). The left of the table shows what each warehouse still has after the
 * allocations typed so far, in the unit of the row, and changes as the dispatcher types. Fill from requests
 * allocates what is still blank from the warehouses in turn, as far as their stock goes. Crates go by the crate,
 * the other units by their loose stock (2 boxes of 20 packs take 40 packs).
 *
 * Saved, each DSP's allocation waits on Dispatch Inventory: Prepare dispatch fills the dispatch with the items, the
 * warehouses, the crates (the oldest first) and the quantities, and links it to the request.
 */
$pageKey = 'inv.dispatch_alloc';

if (!DispatchRequests::ready()) {
    layout_start('Dispatch Allocation');
    echo '<div class="alert alert-warning">Run database/migrations/2027_06_14_dispatch_requests.sql (Super Admin &gt; Database updates) to allocate the dispatch requests of the DSPs.</div>';
    layout_end();
    return;
}

$date = (is_post() ? pdate('alloc_date') : gdate('date')) ?: today();

handle_post(function () use ($pageKey, $date) {
    Access::require($pageKey, 'edit');
    $alloc = [];
    foreach ((array)($_POST['al'] ?? []) as $rid => $byItem) {
        foreach ((array)$byItem as $iid => $byUnit) {
            foreach ((array)$byUnit as $uid => $bySite) {
                foreach ((array)$bySite as $sid => $q) {
                    $alloc[(int)$rid][(int)$iid][(int)$uid][(int)$sid] = $q;
                }
            }
        }
    }
    $n = DispatchRequests::saveAllocation($date, $alloc);
    flash('success', 'Allocation for ' . fdate($date) . ' saved: ' . $n . ' request' . ($n === 1 ? '' : 's') . ' allocated.'
        . (Access::can('inv.dispatch', 'create') ? ' Prepare each DSP\'s dispatch from its column, or from Dispatch Inventory.' : ''));
    redirect(url($pageKey, ['date' => $date]));
});

$reqs = array_values(array_filter(DispatchRequests::forDate($date), fn($r) => Access::siteAllowed($r['site_id'])));
$wh = DispatchRequests::warehouses();
$disp = DispatchRequests::dispatched(array_map(fn($r) => $r['id'], $reqs));
$itemIds = [];
foreach ($reqs as $r) {
    foreach ($r['lines'] as $iid => $_) {
        $itemIds[$iid] = 1;
    }
}
$items = DispatchRequests::items(array_keys($itemIds));
$units = DispatchRequests::units(array_keys($itemIds));
$stock = DispatchRequests::stock(array_keys($itemIds), array_keys($wh));
// the rows: each item in each unit some DSP asked for, in the order of the items
$rows = [];
foreach ($items as $iid => $it) {
    if (!isset($itemIds[$iid])) {
        continue;
    }
    foreach ($units[$iid] ?? [] as $uid => $u) {
        foreach ($reqs as $r) {
            if (isset($r['lines'][$iid][$uid])) {
                $rows[] = ['item' => $it, 'iid' => $iid, 'uid' => $uid, 'u' => $u];
                break;
            }
        }
    }
}
// a line in a unit no longer in the item's U/M set still shows, in the unit it was asked in
foreach ($reqs as $r) {
    foreach ($r['lines'] as $iid => $byUnit) {
        foreach ($byUnit as $uid => $l) {
            if (!isset($units[$iid][$uid])) {
                $units[$iid][$uid] = ['uom_id' => $uid, 'code' => $l['code'], 'name' => $l['code'], 'factor' => $l['factor'], 'crate' => $l['crate'], 'whole' => true, 'base' => '',
                    'one' => Crates::word($iid), 'many' => Crates::word($iid, true)];
                $rows[] = ['item' => $items[$iid] ?? DispatchRequests::item($iid) + ['id' => $iid, 'cat' => ''], 'iid' => $iid, 'uid' => $uid, 'u' => $units[$iid][$uid]];
            }
        }
    }
}
$typed = [];
if (is_post()) {
    foreach ((array)($_POST['al'] ?? []) as $rid => $byItem) {
        foreach ((array)$byItem as $iid => $byUnit) {
            foreach ((array)$byUnit as $uid => $bySite) {
                foreach ((array)$bySite as $sid => $q) {
                    $typed[(int)$rid][(int)$iid][(int)$uid][(int)$sid] = (string)$q;
                }
            }
        }
    }
} else {
    foreach ($reqs as $r) {
        foreach ($r['alloc'] as $iid => $byUnit) {
            foreach ($byUnit as $uid => $bySite) {
                foreach ($bySite as $sid => $q) {
                    $typed[$r['id']][$iid][$uid][$sid] = qty($q);
                }
            }
        }
    }
}
$canEdit = Access::can($pageKey, 'edit');
$canDispatch = Access::can('inv.dispatch', 'create');
$whCodes = DB::pairs('SELECT id, code FROM sites');
// what the script needs: the stock of each pool, the factor of each row, and what was already sent for each request
$cfg = ['wh' => array_keys($wh), 'stock' => (object)[], 'disp' => (object)[], 'units' => (object)[]];
foreach ($stock as $iid => $bySite) {
    foreach ($bySite as $sid => $c) {
        $cfg['stock']->{$iid}[$sid] = ['loose' => $c['loose'], 'crates' => $c['crates']];
    }
}
foreach ($disp as $rid => $byItem) {
    foreach ($byItem as $iid => $bySite) {
        foreach ($bySite as $sid => $c) {
            $cfg['disp']->{$rid}[$iid][$sid] = ['loose' => $c['loose'], 'crates' => $c['crates']];
        }
    }
}
foreach ($units as $iid => $us) {
    foreach ($us as $uid => $u) {
        $cfg['units']->{$iid}[$uid] = ['f' => $u['factor'], 'crate' => $u['crate'] ? 1 : 0, 'whole' => $u['whole'] ? 1 : 0];
    }
}

$actions = page_link('inv.dispatch_requests', [], 'Dispatch Requests', 'btn-outline-secondary', 'card-checklist')
    . ' ' . page_link('inv.dispatch', [], 'Dispatch Inventory', 'btn-outline-secondary', 'truck')
    . ' ' . page_link('rpt.dispatch_unserved', ['from' => $date, 'to' => $date, 'dates' => 'custom'], 'Unserved', 'btn-outline-secondary', 'clipboard-x');
layout_start('Dispatch Allocation', ['actions' => $actions, 'js' => ['js/dispatch_alloc.js']]);
?>
<form method="get" class="card dal-head" id="dalDate">
  <input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <div class="dal-head-main">
    <div>
      <div class="drq-co"><?= h(Settings::get('company_name')) ?></div>
      <h2 class="drq-title">Dispatch Form</h2>
      <p class="dal-sub"><?= count($reqs) ? count($reqs) . ' DSP request' . (count($reqs) === 1 ? '' : 's') . ' for this date. Type how much each warehouse gives each DSP.' : 'No DSP has asked for stock for this date yet.' ?></p>
    </div>
    <div class="dal-date"><label class="form-label" for="dalDateIn">Date</label>
      <div class="d-flex gap-2"><input class="form-control form-control-sm" type="date" id="dalDateIn" name="date" value="<?= h($date) ?>" onchange="this.form.submit()">
      <button class="btn btn-sm btn-outline-secondary">Show</button></div></div>
  </div>
</form>

<?php if (!$wh): ?>
<div class="alert alert-warning">No site is a warehouse yet. Set the type of the cold storages to Warehouse on the Inventory Site List: the stock is allocated from them.</div>
<?php endif; ?>

<?php if ($reqs && $wh): ?>
<form method="post" id="dalForm" class="dal-form"><?= csrf_field() ?><input type="hidden" name="alloc_date" value="<?= h($date) ?>">
<section class="card dal-card">
  <div class="dal-tools">
    <div class="ck-tabs dal-tabs" role="group" aria-label="Show the DSPs">
      <button type="button" class="ck-tab is-on" data-dal-show="">All DSPs <strong><?= count($reqs) ?></strong></button>
      <?php foreach ($reqs as $r): ?><button type="button" class="ck-tab" data-dal-show="<?= (int)$r['id'] ?>"><?= SiteMark::html($r['site_id']) ?> <?= h($r['site_name']) ?></button><?php endforeach; ?>
    </div>
    <?php if ($canEdit): ?>
    <div class="dal-btns">
      <button type="button" class="btn btn-sm btn-outline-primary" data-dal-fill title="Allocate what is still blank from the warehouses in turn, as far as their stock goes"><i class="bi bi-magic"></i> Fill from requests</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-dal-clear><i class="bi bi-eraser"></i> Clear</button>
    </div>
    <?php endif; ?>
  </div>
  <div class="table-responsive dal-scroll"><table class="table table-sm mb-0 dal-grid" id="dalGrid">
    <thead>
      <tr class="dal-h1">
        <th rowspan="2" class="dal-c-item">Code</th><th rowspan="2" class="dal-c-unit">Unit</th>
        <th colspan="<?= count($wh) ?>" class="dal-h-left">Left at the warehouses</th>
        <?php foreach ($reqs as $k => $r): $st = DispatchRequests::status($r, $disp[$r['id']] ?? []); ?>
        <th colspan="<?= count($wh) + 1 ?>" class="dal-h-dsp dal-g<?= $k % 2 ?>" data-r="<?= (int)$r['id'] ?>">
          <div class="dal-dsp">
            <span class="dal-dsp-site"><?= SiteMark::html($r['site_id'], $r['site_name']) ?></span>
            <span class="dal-dsp-name"><?= h($r['dsp_name'] ?: 'No DSP set') ?></span>
            <span class="dal-dsp-meta"><?= safe_link('inv.dispatch_requests', ['a' => 'view', 'id' => $r['id']], $r['request_no']) ?>, <span class="drq-st drq-st-<?= h($st) ?>"><?= h(DispatchRequests::statusText($st)) ?></span></span>
            <span class="dal-dsp-total" data-dal-total="<?= (int)$r['id'] ?>"></span>
            <?php if ($canDispatch && $r['alloc'] && in_array($st, ['allocated', 'partly'], true)): ?>
              <a class="btn btn-sm btn-primary dal-prep" href="<?= h(url('inv.dispatch', ['a' => 'new', 'request' => $r['id']])) ?>"><i class="bi bi-truck"></i> Prepare dispatch</a>
            <?php endif; ?>
          </div>
        </th>
        <?php endforeach; ?>
      </tr>
      <tr class="dal-h2">
        <?php foreach ($wh as $sid => $wn): ?><th class="num dal-c-left" title="<?= h($wn) ?>"><?= SiteMark::html($sid, $wn) ?></th><?php endforeach; ?>
        <?php foreach ($reqs as $k => $r): ?>
          <th class="num dal-c-req dal-g<?= $k % 2 ?>" data-r="<?= (int)$r['id'] ?>">Request</th>
          <?php foreach ($wh as $sid => $wn): ?><th class="num dal-c-al dal-g<?= $k % 2 ?>" data-r="<?= (int)$r['id'] ?>" title="<?= h($wn) ?>"><?= SiteMark::html($sid, (string)($whCodes[$sid] ?? $wn)) ?></th><?php endforeach; ?>
        <?php endforeach; ?>
      </tr>
    </thead>
    <tbody>
    <?php $lastItem = 0; $lastCat = null; $colN = 2 + count($wh) + count($reqs) * (count($wh) + 1);
    foreach ($rows as $row): $iid = $row['iid']; $uid = $row['uid']; $u = $row['u']; $ucode = DispatchRequests::unitKey($u);
        $cat = (string)($row['item']['cat'] ?? ''); ?>
      <?php if ($cat !== $lastCat): $lastCat = $cat; ?>
      <tr class="dal-cat"><th colspan="<?= $colN ?>"><span><?= h($cat !== '' ? $cat : 'Other items') ?></span></th></tr>
      <?php endif; ?>
      <tr class="dal-row<?= $iid !== $lastItem ? ' is-first' : '' ?>" data-item="<?= (int)$iid ?>" data-uom="<?= (int)$uid ?>">
        <td class="dal-c-item"><?php if ($iid !== $lastItem): ?><strong><?= h($row['item']['code']) ?></strong><span><?= h($row['item']['name']) ?></span><?php endif; ?></td>
        <td class="dal-c-unit<?= $u['crate'] ? ' is-crate' : '' ?>"><?= h($ucode) ?></td>
        <?php foreach ($wh as $sid => $wn): ?><td class="num dal-c-left" data-left="<?= (int)$sid ?>" data-label="Left at <?= h($wn) ?>"></td><?php endforeach; ?>
        <?php foreach ($reqs as $k => $r):
            $l = $r['lines'][$iid][$uid] ?? null; ?>
          <td class="num dal-c-req dal-g<?= $k % 2 ?><?= $l ? '' : ' is-none' ?>" data-r="<?= (int)$r['id'] ?>" data-q="<?= $l ? h((string)$l['qty']) : '0' ?>" data-label="<?= h($r['site_name']) ?> request"><?= $l ? h(qty($l['qty'])) : '' ?></td>
          <?php foreach ($wh as $sid => $wn): ?>
          <td class="dal-c-al dal-g<?= $k % 2 ?>" data-r="<?= (int)$r['id'] ?>" data-label="From <?= h($wn) ?>">
            <?php if ($l && $sid !== (int)$r['site_id']): // v13: a site run by a DSP but kept as a warehouse does not give to itself ?><input class="form-control form-control-sm text-end" name="al[<?= (int)$r['id'] ?>][<?= (int)$iid ?>][<?= (int)$uid ?>][<?= (int)$sid ?>]"
              value="<?= h($typed[$r['id']][$iid][$uid][$sid] ?? '') ?>" inputmode="decimal" placeholder="0" data-site="<?= (int)$sid ?>" data-whole="<?= $u['whole'] ? 1 : 0 ?>"
              aria-label="<?= h($row['item']['code'] . ' ' . $ucode . ' for ' . $r['site_name'] . ' from ' . $wn) ?>"<?= $canEdit ? '' : ' readonly' ?>><?php endif; ?>
          </td>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </tr>
    <?php $lastItem = $iid; endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php if ($canEdit): ?>
<div class="drq-actions">
  <button class="btn btn-primary" name="save" value="1"><i class="bi bi-check2-square"></i> Save allocation</button>
  <span class="drq-summary" data-dal-summary aria-live="polite"></span>
</div>
<?php endif; ?>
</form>
<script type="application/json" id="dalConfig"><?= json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php elseif ($wh): ?>
<div class="card card-body dal-none">
  <p class="mb-2"><strong>Nothing to allocate for <?= h(fdate($date)) ?>.</strong> The DSPs place their requests on Dispatch Requests; each one shows here as a column of its own.</p>
  <div class="d-flex flex-wrap gap-2"><?= page_link('inv.dispatch_requests', ['a' => 'new', 'request_date' => $date], 'Place a request', 'btn-outline-primary', 'plus-lg', 'create') ?>
  <a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['date' => date('Y-m-d', strtotime($date . ' +1 day'))])) ?>">Next day <i class="bi bi-chevron-right"></i></a></div>
</div>
<?php endif; ?>
<?php
layout_end();
