<?php
declare(strict_types=1);

/**
 * v12: Inventory > Dispatch Requests, the DSP / cashier dispatch request.
 *
 * A DSP (an outlet or a van store, and the cashier or salesman who runs it) asks the warehouses for stock for a date.
 * The form lists every item in each unit of its U/M set (kg, pack, a box of 20 packs, a sack of 25 kg, crates):
 *   Warehouse stocks availability  what each warehouse holds, in that unit (crates are counted, the other units are
 *                                  the loose stock divided by the unit's factor)
 *   Total                          the warehouses together
 *   Submitted request              what the other DSPs asked for the same date and were not sent yet (in any
 *                                  unit of the same stock)
 *   Available balance              Total less Submitted request
 *   Place request                  what this DSP asks for
 * and the totals of each unit at the bottom. Save & Submit Request keeps it; the request is then shown as submitted,
 * with Edit Submitted Request to change it until the dispatcher sends it. One request per site and date.
 * The dispatcher allocates it on Dispatch Allocation and sends it from Dispatch Inventory.
 */
$pageKey = 'inv.dispatch_requests';
$a = g('a', 'list');

if (!DispatchRequests::ready()) {
    layout_start('Dispatch Requests');
    echo '<div class="alert alert-warning">Run database/migrations/2027_06_14_dispatch_requests.sql (Super Admin &gt; Database updates) to take the dispatch requests of the DSPs.</div>';
    layout_end();
    return;
}

$req = null;
if (in_array($a, ['view', 'edit'], true)) {
    $req = DispatchRequests::load(gint('id') ?? 0);
    if (!$req) {
        flash('warning', 'Dispatch request not found.');
        redirect(url($pageKey));
    }
    if (!Access::siteAllowed($req['site_id'])) {
        Access::denyPage($pageKey, 'open a request of another site on');
    }
}

handle_post(function () use ($pageKey, $a, $req) {
    if ((string)p('do') === 'cancel' && $req) {
        Access::require($pageKey, 'edit');
        DispatchRequests::cancel($req, trim((string)p('reason')));
        flash('success', 'Request ' . $req['request_no'] . ' cancelled. The dispatcher will not send it.');
        redirect(url($pageKey, ['a' => 'view', 'id' => $req['id']]));
    }
    Access::require($pageKey, $req ? 'edit' : 'create');
    $date = pdate('request_date', today()) ?: today();
    $site = pint('site_id') ?? 0;
    $lines = [];
    foreach ((array)($_POST['q'] ?? []) as $iid => $byUnit) {
        foreach ((array)$byUnit as $uid => $v) {
            $lines[(int)$iid][(int)$uid] = $v;
        }
    }
    $id = DispatchRequests::save($a === 'edit' ? $req : null, $site, $date, $lines, (string)p('memo'), (string)p('dsp'), p('set_site_dsp') === '1');
    $r = DispatchRequests::load($id);
    $done = DispatchRequests::$saved;
    flash('success', 'Request ' . $r['request_no'] . ' ' . ($a === 'edit' ? 'updated' : 'submitted') . ' for ' . fdate($r['request_date'])
        . ($r['dsp_name'] ? ' (' . $r['dsp_name'] . ')' : '') . '. The dispatcher sees it on Dispatch Allocation.'
        . (isset($done['added']) ? ' ' . $done['added'] . ' was added to the Sales Rep List.' : '')
        . (isset($done['site']) ? ' ' . ($r['dsp_name'] ?: 'The DSP') . ' is now the DSP / cashier of ' . $done['site'] . ' on the Inventory Site List.' : ''));
    redirect(url($pageKey, ['a' => 'view', 'id' => $id]));
});

$statusCls = fn(string $s): string => 'drq-st drq-st-' . $s;

// ------------------------------------------------------------------ the list
if ($a === 'list') {
    $from = gdate('from', date('Y-m-d', strtotime(today() . ' -7 days')));
    $to = gdate('to', date('Y-m-d', strtotime(today() . ' +7 days')));
    $siteF = gint('site_id');
    $statusF = (string)g('status', '');
    $sites = DispatchRequests::dspSites();
    $w = 'WHERE d.request_date BETWEEN :f AND :t';
    $p = ['f' => $from, 't' => $to];
    if ($siteF) {
        $w .= ' AND d.site_id = :s';
        $p['s'] = $siteF;
    }
    [$sf, $sp] = Access::siteFilter('d.site_id', 'drs');
    $rows = DB::all("SELECT d.*, s.name AS site_name, rep.name AS dsp_name, u.full_name AS requested_name, au.full_name AS allocated_name
                       FROM dispatch_requests d JOIN sites s ON s.id = d.site_id LEFT JOIN sales_reps rep ON rep.id = COALESCE(d.sales_rep_id, s.sales_rep_id)
                       LEFT JOIN users u ON u.id = d.requested_by LEFT JOIN users au ON au.id = d.allocated_by
                       $w $sf ORDER BY d.request_date DESC, s.id", $p + $sp);
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $full = [];
    foreach ($ids ? array_map(fn($i) => DispatchRequests::load($i), $ids) : [] as $r) {
        $full[$r['id']] = $r;
    }
    $disp = DispatchRequests::dispatched($ids);
    $list = [];
    foreach ($rows as $r) {
        $f = $full[(int)$r['id']];
        $st = DispatchRequests::status($f, $disp[$f['id']] ?? []);
        if ($statusF !== '' && $st !== $statusF) {
            continue;
        }
        $n = 0;
        $parts = [];
        foreach ($f['lines'] as $iid => $byUnit) {
            $n++;
            foreach ($byUnit as $l) {
                $k = $l['crate'] ? strtolower(Crates::word((int)$iid, true)) : $l['code'];
                $parts[$k] = ($parts[$k] ?? 0) + $l['qty'];
            }
        }
        $list[] = $f + ['st' => $st, 'n' => $n, 'parts' => $parts];
    }
    $actions = Access::can($pageKey, 'create') ? btn_link(url($pageKey, ['a' => 'new']), 'New request', 'btn-primary', 'plus-lg') : '';
    $actions .= ' ' . page_link('inv.dispatch_alloc', [], 'Dispatch Allocation', 'btn-outline-secondary', 'diagram-3');
    $actions .= ' ' . page_link('rpt.dispatch_unserved', [], 'Unserved requests', 'btn-outline-secondary', 'clipboard-x');
    layout_start('Dispatch Requests', ['actions' => $actions]);
    ?>
<form class="filters row g-2 align-items-end mb-3" method="get">
  <input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <div class="col-6 col-md-auto"><label class="form-label">From</label><input class="form-control form-control-sm" type="date" name="from" value="<?= h($from) ?>"></div>
  <div class="col-6 col-md-auto"><label class="form-label">To</label><input class="form-control form-control-sm" type="date" name="to" value="<?= h($to) ?>"></div>
  <div class="col-6 col-md-auto"><label class="form-label">Request for</label><select class="form-select form-select-sm" name="site_id" data-no-combo><?= options($sites, $siteF, 'All sites') ?></select></div>
  <div class="col-6 col-md-auto"><label class="form-label">Status</label><select class="form-select form-select-sm" name="status" data-no-combo><?= options(['submitted' => 'Submitted', 'allocated' => 'Allocated', 'partly' => 'Partly dispatched', 'dispatched' => 'Dispatched', 'cancelled' => 'Cancelled'], $statusF, 'All') ?></select></div>
  <div class="col-12 col-md-auto"><button class="btn btn-sm btn-secondary w-100"><i class="bi bi-funnel"></i> Show</button></div>
</form>
<div class="card">
  <div class="table-responsive"><table class="table table-sm table-hover mb-0 drq-list">
    <thead><tr><th>Date</th><th>No.</th><th>Request for</th><th>DSP / cashier</th><th class="num">Items</th><th>Asked for</th><th>Status</th><th>Placed by</th></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="8" class="empty-row text-muted text-center py-4">No dispatch requests for these dates.<?php if (Access::can($pageKey, 'create')): ?> <a href="<?= h(url($pageKey, ['a' => 'new'])) ?>">Place a request</a><?php endif; ?></td></tr><?php endif; ?>
    <?php foreach ($list as $r): ?>
      <tr>
        <td class="drq-c-date"><?= h(fdate($r['request_date'])) ?></td>
        <td class="drq-c-no"><a href="<?= h(url($pageKey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= h($r['request_no']) ?></a></td>
        <td class="drq-c-site"><?= SiteMark::html($r['site_id'], $r['site_name']) ?></td>
        <td class="drq-c-dsp"><?= h($r['dsp_name'] ?: '') ?></td>
        <td class="num drq-c-n" data-label="Items"><?= (int)$r['n'] ?></td>
        <td class="drq-c-parts" data-label="Asked for"><?= h(implode(', ', array_map(fn($k, $v) => qty($v) . ' ' . $k, array_keys($r['parts']), $r['parts']))) ?></td>
        <td class="drq-c-st"><span class="<?= h($statusCls($r['st'])) ?>"><?= h(DispatchRequests::statusText($r['st'])) ?></span></td>
        <td class="drq-c-by"><?= h($r['requested_name'] ?? '') ?><span class="text-muted small d-block"><?= h(fdatetime($r['submitted_at'])) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php
    layout_end();
    return;
}

// ------------------------------------------------------------------ one request: what was asked, allocated and sent
if ($a === 'view') {
    $disp = DispatchRequests::dispatched([$req['id']])[$req['id']] ?? [];
    $st = DispatchRequests::status($req, $disp);
    $served = DispatchRequests::served($req, $disp);
    $units = DispatchRequests::units(array_keys($req['lines']));
    $items = DispatchRequests::items(array_keys($req['lines']));
    $whNames = DB::pairs('SELECT id, name FROM sites');
    $locked = $st === 'cancelled' || DispatchRequests::hasDispatch($req['id']);
    $actions = btn_link(url($pageKey), 'All requests', 'btn-outline-secondary', 'arrow-left');
    if (!$locked && Access::can($pageKey, 'edit')) {
        $actions .= ' ' . btn_link(url($pageKey, ['a' => 'edit', 'id' => $req['id']]), 'Edit Submitted Request', 'btn-primary', 'pencil');
    }
    if ($st === 'cancelled' && Access::can($pageKey, 'edit')) {
        $actions .= ' ' . btn_link(url($pageKey, ['a' => 'new', 'site_id' => $req['site_id'], 'request_date' => $req['request_date']]), 'Request again', 'btn-primary', 'arrow-counterclockwise');
    }
    $actions .= ' <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>';
    layout_start('Dispatch Request ' . $req['request_no'], ['actions' => $actions]);
    $dispatches = DispatchRequests::dispatches($req['id']);
    $company = Settings::get('company_name');
    ?>
<div class="drq-view">
  <section class="card drq-head">
    <div class="drq-head-top">
      <div>
        <div class="drq-co"><?= h($company) ?></div>
        <h2 class="drq-title">DSP/Cashier Dispatch Request</h2>
      </div>
      <div class="drq-head-st"><span class="<?= h($statusCls($st)) ?>"><?= h(DispatchRequests::statusText($st)) ?></span></div>
    </div>
    <dl class="drq-facts">
      <dt>Date requested</dt><dd><?= h(fdate($req['request_date'])) ?></dd>
      <dt>Request for</dt><dd><?= SiteMark::html($req['site_id'], $req['site_name']) ?></dd>
      <dt>DSP / cashier</dt><dd><?= h($req['dsp_name'] ?: 'No DSP chosen') ?></dd>
      <dt>Placed by</dt><dd><?= h($req['requested_name'] ?? '') ?>, <?= h(fdatetime($req['submitted_at'])) ?><?php if ($req['updated_at']): ?><span class="text-muted"> (changed <?= h(fdatetime($req['updated_at'])) ?>)</span><?php endif; ?></dd>
      <?php if ($req['allocated_at']): ?><dt>Allocated by</dt><dd><?= h($req['allocated_name'] ?? '') ?>, <?= h(fdatetime($req['allocated_at'])) ?></dd><?php endif; ?>
      <?php if ($dispatches): ?><dt>Dispatched</dt><dd><?php foreach ($dispatches as $i => $d): ?><?= $i ? ', ' : '' ?><?= safe_link('inv.dispatch', ['a' => 'view', 'id' => $d['id']], $d['txn_no']) ?><?= (int)$d['is_voided'] ? ' <span class="text-muted">(void)</span>' : '' ?><?php endforeach; ?></dd><?php endif; ?>
      <?php if ($req['memo']): ?><dt>Memo</dt><dd><?= h($req['memo']) ?></dd><?php endif; ?>
      <?php if ($st === 'cancelled'): ?><dt>Cancelled</dt><dd><?= h(fdatetime($req['cancelled_at'])) ?></dd><?php endif; ?>
    </dl>
  </section>

  <section class="card drq-sent">
    <div class="table-responsive"><table class="table table-sm mb-0 drq-sent-table">
      <thead><tr><th>Item code</th><th>Unit</th><th class="num">Requested</th><th>Allocated</th><th class="num">Dispatched</th><th class="num">Unserved</th></tr></thead>
      <tbody>
      <?php foreach ($req['lines'] as $iid => $byUnit): $it = $items[$iid] ?? ['code' => '#' . $iid, 'name' => '']; ?>
        <?php foreach ($byUnit as $uid => $l): $u = $units[$iid][$uid] ?? ['crate' => $l['crate'], 'code' => $l['code'], 'name' => $l['code']];
            $al = $req['alloc'][$iid][$uid] ?? []; $got = $served[$iid][$uid] ?? 0.0; $left = max(0.0, $l['qty'] - $got); ?>
        <tr class="<?= $left > 0.00005 && $disp ? 'drq-short' : '' ?>">
          <td class="drq-c-item"><strong><?= h($it['code']) ?></strong><span><?= h($it['name']) ?></span></td>
          <td class="drq-c-unit" data-label="Unit"><?= h(DispatchRequests::unitLabel($u)) ?></td>
          <td class="num" data-label="Requested"><?= h(qty($l['qty'])) ?></td>
          <td class="drq-c-alloc" data-label="Allocated"><?php if ($al): ?><?php foreach ($al as $sid => $q): ?><span class="drq-al"><?= SiteMark::html($sid) ?><?= h($whNames[$sid] ?? '') ?> <strong><?= h(qty($q)) ?></strong></span><?php endforeach; ?><?php else: ?><span class="text-muted">Not yet</span><?php endif; ?></td>
          <td class="num" data-label="Dispatched"><?= $disp ? h(qty($got)) : '<span class="text-muted">0</span>' ?></td>
          <td class="num drq-c-left" data-label="Unserved"><?= h(qty($left)) ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <?php if (!$locked && Access::can($pageKey, 'edit')): ?>
  <form method="post" class="card card-body drq-cancel no-print" onsubmit="return confirm('Cancel request <?= h($req['request_no']) ?>? The dispatcher will not send it.')">
    <?= csrf_field() ?><input type="hidden" name="do" value="cancel">
    <div class="drq-cancel-row">
      <div class="drq-cancel-text"><strong>Not needed after all?</strong><span>Cancel the request before it is dispatched. A cancelled request can be placed again.</span></div>
      <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Reason (kept in the audit trail)" aria-label="Reason for cancelling">
      <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle"></i> Cancel request</button>
    </div>
  </form>
  <?php endif; ?>
</div>
<?php
    layout_end();
    return;
}

// ------------------------------------------------------------------ the form (new, edit)
if ($a === 'edit') {
    Access::require($pageKey, 'edit');
    if ($req['status'] === 'cancelled' || DispatchRequests::hasDispatch($req['id'])) {
        flash('warning', 'Request ' . $req['request_no'] . ' ' . ($req['status'] === 'cancelled' ? 'is cancelled' : 'has been dispatched') . ': it can not be changed.');
        redirect(url($pageKey, ['a' => 'view', 'id' => $req['id']]));
    }
} else {
    Access::require($pageKey, 'create');
}
$sites = DispatchRequests::dspSites();
if (!$sites) {
    layout_start('DSP/Cashier Dispatch Request');
    echo '<div class="alert alert-warning">There is no outlet or van site you may request stock for. ' . h(DispatchRequests::whyNoSite()) . '</div>';
    layout_end();
    return;
}
// the date and the site as sent back, as chosen on the page (it reloads), or as saved
$date = is_post() ? (pdate('request_date', today()) ?: today()) : (gdate('request_date') ?: ($req ? $req['request_date'] : today()));
$siteId = is_post() ? (pint('site_id') ?? 0) : (gint('site_id') ?? ($req ? $req['site_id'] : DispatchRequests::defaultSite($sites)));
if (!isset($sites[$siteId])) {
    $siteId = (int)array_key_first($sites);
}
// a new request for a site and date that already has one opens that one
if ($a === 'new' && !is_post() && ($have = DispatchRequests::find($siteId, $date)) && $have['status'] !== 'cancelled') {
    flash('info', $sites[$siteId] . ' already has request ' . $have['request_no'] . ' for ' . fdate($date) . '.');
    redirect(url($pageKey, ['a' => 'view', 'id' => $have['id']]));
}
$wh = DispatchRequests::sourcesFor($siteId);   // v13: a site run by a DSP but kept as a warehouse is not its own source
$items = DispatchRequests::items($req ? array_keys($req['lines']) : []);
$units = DispatchRequests::units(array_keys($items));
$stock = DispatchRequests::stock(array_keys($items), array_keys($wh));
$others = DispatchRequests::others($date, $req['id'] ?? null);
$typed = [];
if (is_post()) {
    foreach ((array)($_POST['q'] ?? []) as $iid => $byUnit) {
        foreach ((array)$byUnit as $uid => $v) {
            $typed[(int)$iid][(int)$uid] = (string)$v;
        }
    }
} elseif ($req) {
    foreach ($req['lines'] as $iid => $byUnit) {
        foreach ($byUnit as $uid => $l) {
            $typed[$iid][$uid] = qty($l['qty']);
        }
    }
}
// v13: the DSP / cashier is chosen in a box: the person answerable for the site comes first (Inventory Site List);
// a site with no one yet takes the person chosen when "Make ... the DSP of the site" stays ticked
$dsp = DispatchRequests::dspOf($siteId);
$siteOpts = [];
$siteDsp = [];
foreach ($sites as $sid => $sn) {
    $d = DispatchRequests::dspOf((int)$sid);
    $siteOpts[$sid] = $sn . ($d ? ' (' . $d['name'] . ')' : '');
    $siteDsp[$sid] = $d ? (int)$d['id'] : 0;
}
$dspChoices = DispatchRequests::dspChoices();
$dspValue = is_post() ? (string)p('dsp')
    : (($req && $req['sales_rep_id'] && (int)$req['site_id'] === $siteId) ? (string)(int)$req['sales_rep_id'] : DispatchRequests::suggestDsp($siteId));
$dspFound = false;
foreach ($dspChoices as $g) {
    $dspFound = $dspFound || isset($g[$dspValue]);
}
if (!$dspFound && $dspValue !== '' && ctype_digit($dspValue)) {
    // a person no longer active, kept on the request
    $dspChoices['On this request'] = [$dspValue => (string)DB::value('SELECT name FROM sales_reps WHERE id = :id', ['id' => (int)$dspValue])];
}
$setSiteDsp = is_post() ? p('set_site_dsp') === '1' : true;
$dspSelect = '<select class="form-select form-select-sm" name="dsp" id="drqDsp" data-combo' . QuickAdd::attr('rep') . '>'
    . '<option value="">' . ($dspChoices ? '— choose the DSP / cashier —' : '— none on the Sales Rep List yet —') . '</option>';
foreach ($dspChoices as $group => $opts) {
    $dspSelect .= '<optgroup label="' . h($group) . '">';
    foreach ($opts as $v => $label) {
        $dspSelect .= '<option value="' . h((string)$v) . '"' . ((string)$v === $dspValue ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    $dspSelect .= '</optgroup>';
}
$dspSelect .= '</select>';
$colN = 6 + count($wh);
$title = $req ? 'Edit Dispatch Request ' . $req['request_no'] : 'New Dispatch Request';
layout_start($title, ['actions' => btn_link($req ? url($pageKey, ['a' => 'view', 'id' => $req['id']]) : url($pageKey), $req ? 'Cancel' : 'All requests', 'btn-outline-secondary', $req ? '' : 'arrow-left'),
    'js' => ['js/dispatch_request.js']]);
?>
<form method="post" id="drqForm" class="drq-form" data-reload="<?= h(url($pageKey, ['a' => $a] + ($req ? ['id' => $req['id']] : []))) ?>"><?= csrf_field() ?>
<section class="card drq-head">
  <div class="drq-head-top">
    <div>
      <div class="drq-co"><?= h(Settings::get('company_name')) ?></div>
      <h2 class="drq-title">DSP/Cashier Dispatch Request</h2>
    </div>
    <?php if ($req): ?><div class="drq-head-st"><span class="<?= h($statusCls(DispatchRequests::status($req))) ?>"><?= h($req['request_no']) ?>, <?= h(DispatchRequests::statusText(DispatchRequests::status($req))) ?></span></div><?php endif; ?>
  </div>
  <div class="row g-2 drq-head-fields">
    <?= input_field('request_date', 'Date requested', $date, ['type' => 'date', 'class' => 'col-6 col-md-3 col-xl-2', 'extra' => 'data-drq-reload']) ?>
    <?= select_field('site_id', 'Request for (DSP site)', $siteOpts, $siteId, ['class' => 'col-6 col-md-4 col-xl-3', 'extra' => 'data-drq-reload data-no-combo', 'no_add' => true]) ?>
    <div class="col-12 col-md-5 col-xl-3 drq-dsp-field" data-site-dsp="<?= h(json_encode($siteDsp)) ?>"><label class="form-label" for="drqDsp">DSP / cashier</label><?= $dspSelect ?>
      <?php if (!$dspChoices): ?><div class="form-text">Add the DSP with <em>Add new</em> in the box, or on the Sales Rep List (Kind: Van salesman or Cashier).</div><?php endif; ?>
      <label class="drq-setsite"<?= $dsp ? ' hidden' : '' ?>><input class="form-check-input" type="checkbox" name="set_site_dsp" value="1"<?= $setSiteDsp ? ' checked' : '' ?>>
        <span>Also make them the DSP / cashier of <strong data-drq-site-name><?= h($sites[$siteId]) ?></strong> (Inventory Site List)</span></label></div>
    <?= input_field('memo', 'Memo', is_post() ? (string)p('memo') : ($req['memo'] ?? ''), ['class' => 'col-12 col-xl-4', 'extra' => 'maxlength="255" placeholder="For the dispatcher (optional)"']) ?>
  </div>
</section>

<?php if (!$wh): ?>
<div class="alert alert-warning">No site is a warehouse yet, so no stock can be shown. Set the type of the cold storages to Warehouse on the Inventory Site List.</div>
<?php endif; ?>

<section class="card drq-grid-card">
  <div class="drq-tools">
    <div class="drq-find"><i class="bi bi-search" aria-hidden="true"></i><input type="search" class="form-control form-control-sm" placeholder="Find an item by code or name" aria-label="Find an item by code or name" data-drq-find></div>
    <label class="drq-only"><input class="form-check-input" type="checkbox" data-drq-only> Only the items I request</label>
    <label class="drq-only" title="Hides the items with nothing left to request in any unit (an item already in this request always shows)"><input class="form-check-input" type="checkbox" data-drq-nonzero checked> Do not show items with zero balance</label>
    <div class="drq-legend">Stock now at <?= h(count($wh) === 1 ? reset($wh) : count($wh) . ' warehouses') ?>; crates and sacks are counted, the other units are the loose stock.</div>
  </div>
  <div class="table-responsive drq-scroll"><table class="table table-sm mb-0 drq-grid" id="drqGrid">
    <thead>
      <tr class="drq-h1"><th rowspan="2" class="drq-c-item">Item code</th><th rowspan="2" class="drq-c-unit">Unit</th>
        <?php if ($wh): ?><th colspan="<?= count($wh) ?>" class="drq-h-wh">Warehouse stocks availability</th><?php endif; ?>
        <th rowspan="2" class="num drq-c-total">Total</th><th rowspan="2" class="num drq-c-sub" title="What the other DSPs and cashiers asked for on this date and were not sent yet">Submitted request</th><th rowspan="2" class="num drq-c-bal">Available balance</th><th rowspan="2" class="drq-c-req">Place request</th></tr>
      <tr class="drq-h2"><?php foreach ($wh as $sid => $wn): ?><th class="num drq-c-wh"><?= SiteMark::html($sid, $wn) ?></th><?php endforeach; ?></tr>
    </thead>
    <tbody>
    <?php
    // a bigger whole unit shows the whole units there are; the exact figure (and in the base unit) is on the cell's tip
    $exact = function (float $v, array $u): string {
        if (!empty($u['crate']) || abs((float)$u['factor'] - 1) <= 0.000001 || DispatchRequests::fig($v, $u) === qty(round($v, 4))) {
            return '';
        }
        return ' title="' . h(qty(round($v, 4)) . ' ' . $u['code'] . ' (' . qty(round($v * (float)$u['factor'], 4)) . ' ' . $u['base'] . ')') . '"';
    };
    $lastCat = null; foreach ($items as $iid => $it): $us = $units[$iid] ?? []; if (!$us) { continue; } ?>
      <?php if ($it['cat'] !== $lastCat): $lastCat = $it['cat']; ?>
        <tr class="drq-cat" data-cat><th colspan="<?= $colN ?>"><?= h($it['cat'] !== '' ? $it['cat'] : 'Other items') ?></th></tr>
      <?php endif; ?>
      <?php $first = true; foreach ($us as $uid => $u):
          $cells = [];
          $total = 0.0;
          foreach ($wh as $sid => $wn) {
              $v = DispatchRequests::inUnit($stock[$iid][$sid] ?? [], $u);
              $cells[$sid] = $v;
              $total += $v;
          }
          $o = $others[$iid] ?? null;
          $sub = $o ? ($u['crate'] ? $o['crates'] : round($o['loose'] / max($u['factor'], 0.000001), 4)) : 0.0;
          $bal = round($total - $sub, 4);
          $val = $typed[$iid][$uid] ?? '';
          $ucode = DispatchRequests::unitKey($u);
      ?>
      <tr class="drq-row<?= $first ? ' is-first' : '' ?>" data-item="<?= (int)$iid ?>" data-unit="<?= h($ucode) ?>"<?= !$u['crate'] && $u['factor'] > 1.0000001 ? ' data-big="1"' : '' ?> data-find="<?= h(mb_strtolower($it['code'] . ' ' . $it['name'])) ?>">
        <td class="drq-c-item"><?php if ($first): ?><strong><?= h($it['code']) ?></strong><span><?= h($it['name']) ?></span><?php else: ?><span class="drq-same" aria-label="<?= h($it['code']) ?>"><?= h($it['code']) ?></span><?php endif; ?></td>
        <td class="drq-c-unit<?= $u['crate'] ? ' is-crate' : '' ?>"><?= h(DispatchRequests::unitLabel($u)) ?></td>
        <?php foreach ($cells as $sid => $v): ?><td class="num drq-c-wh" data-label="<?= h($wh[$sid]) ?>" data-v="<?= h((string)$v) ?>"<?= $exact($v, $u) ?>><?= h(DispatchRequests::fig($v, $u)) ?></td><?php endforeach; ?>
        <td class="num drq-c-total" data-label="Total" data-v="<?= h((string)$total) ?>"<?= $exact($total, $u) ?>><?= h(DispatchRequests::fig($total, $u)) ?></td>
        <td class="num drq-c-sub" data-label="Submitted request" data-v="<?= h((string)$sub) ?>"<?= $o && $sub > 0 ? ' title="' . h(implode("\n", $o['who'])) . '"' : '' ?>><?= h(DispatchRequests::fig($sub, $u, false)) ?></td>
        <td class="num drq-c-bal<?= $bal < -0.00005 ? ' is-neg' : '' ?>" data-label="Available balance" data-v="<?= h((string)$bal) ?>"<?= $exact($bal, $u) ?>><?= h(DispatchRequests::fig($bal, $u)) ?></td>
        <td class="drq-c-req"><div class="input-group input-group-sm drq-in">
          <input class="form-control text-end" name="q[<?= (int)$iid ?>][<?= (int)$uid ?>]" value="<?= h($val) ?>" inputmode="decimal" placeholder="0"
            data-whole="<?= $u['whole'] ? 1 : 0 ?>" aria-label="<?= h('Request of ' . $it['code'] . ' in ' . DispatchRequests::unitLabel($u)) ?>">
          <span class="input-group-text"><?= h($ucode) ?></span></div>
          <div class="drq-over" hidden>More than the warehouses have left: the dispatcher may not serve all of it.</div></td>
      </tr>
      <?php $first = false; endforeach; ?>
    <?php endforeach; ?>
    </tbody>
    <tfoot data-drq-totals></tfoot>
  </table></div>
  <div class="drq-empty text-muted" data-drq-empty hidden>No item matches.</div>
</section>

<div class="drq-actions">
  <button class="btn btn-primary" name="save" value="1"><i class="bi bi-send-check"></i> Save &amp; Submit Request</button>
  <a class="btn btn-outline-secondary" href="<?= h($req ? url($pageKey, ['a' => 'view', 'id' => $req['id']]) : url($pageKey)) ?>">Cancel</a>
  <span class="drq-summary" data-drq-summary aria-live="polite"></span>
</div>
</form>
<?php
layout_end();
