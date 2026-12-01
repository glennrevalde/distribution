<?php
declare(strict_types=1);

/**
 * v12: Point of Sale > Reports > DSP Sales & Collection Report, the DSP's (a cashier's or a van salesman's) report of
 * the day, set out like the company's paper form:
 *   the company (logo, name, address, telephone, e-mail), the title and the date
 *   Cash/GCash/Bank Sales  each customer who paid at once, the quantity sold in each unit of measure and its amount
 *   Credit Sales           each customer charged on account, the same way
 *   Collection             each customer paying an account: the payment type and the amount
 *   Cash Summary           by payment type, the sales and the collections, and the total
 *   Prepared by (the DSP's signature over the printed name) and Cash received by (Accounting/Finance)
 * Filtered by the date and the DSP / cashier. A user without the POS cashier reports sees only their own report.
 * Print gives the form on an A4 page, with blank lines to write in.
 * v18: one, two or all DSPs and sales representatives together (tick them in the DSP / cashier box): their sales and
 * collections in one report, each line naming whose it is, and a Summary by DSP. The post-dated checks received that
 * day are listed under Post-Dated Checks, and left out of the Cash Summary.
 */
$pageKey = 'rpt.dsp_sales_collection';
$date = gdate('date') ?: today();
// v13: every DSP to choose from, by group: van salesmen and cashiers, the other sales representatives, and the POS
// users not on the Sales Rep List yet ("u9"); a cashier without the cashier reports has only themselves
$choices = DspReport::choices();
$flat = DspReport::flat($choices);
// v18: one or several DSPs: dsp=5 (as before), dsp=5,7,u9 or dsp[]=5&dsp[]=7 (the tick boxes), or dsp=all
$dspRaw = $_GET['dsp'] ?? '';
if ((is_string($dspRaw) && trim($dspRaw) === '') && gint('rep_id')) {
    $dspRaw = (string)gint('rep_id');
}
$isAll = is_string($dspRaw) && trim($dspRaw) === 'all';
$reps = $flat ? DspReport::picks(is_array($dspRaw) ? $dspRaw : ($isAll ? 'all' : (string)$dspRaw), $flat) : [];
if (!$reps && $flat) {
    $own = DspReport::own();
    $reps = DspReport::picks($own !== '' && isset($flat[$own]) ? $own : (string)array_key_first($flat), $flat);
}
$isAll = count($flat) > 1 && count($reps) === count($flat);
$dspValue = $isAll ? 'all' : implode(',', array_keys($reps));
$rep = $reps ? reset($reps) : null;
$many = count($reps) > 1;
$print = g('print') === '1';
if ($print) {
    Access::require($pageKey, 'print');
}
$data = $reps ? DspReport::build($reps, $date) : null;
$repNames = array_map(fn($r) => (string)$r['name'], array_values($reps));
$whoText = $isAll ? 'All DSPs and sales representatives' : implode(', ', $repNames);
if ($rep) {
    Audit::log($print ? 'print' : 'view', 'pos', 'report', null, 'DSP Sales & Collection Report: ' . ($isAll ? 'all DSPs (' . count($reps) . ')' : implode(', ', $repNames)) . ', ' . fdate($date), ['page_key' => $pageKey]);
}

$s = Settings::all();
$logo = Logo::path() !== null ? '<img class="dsr-logo" src="' . h(Logo::url()) . '" alt="">' : '';
$longDate = date('F j, Y', strtotime($date));

/** A sales table (cash or credit): the customer once, a line per unit of measure; blank lines up to $pad when printed */
$salesTable = function (array $rows, float $total, string $empty, int $pad): string {
    $html = '<table class="dsr-table"><colgroup><col class="dsr-w-name"><col class="dsr-w-um"><col class="dsr-w-amt"></colgroup>'
        . '<thead><tr><th>Name</th><th>U/M</th><th class="num">Amount</th></tr></thead><tbody>';
    $n = 0;
    if (!$rows) {
        $html .= '<tr class="dsr-empty"><td colspan="3">' . h($empty) . '</td></tr>';
    }
    foreach ($rows as $r) {
        $span = count($r['units']);
        foreach ($r['units'] as $i => $u) {
            $html .= '<tr' . ($i === 0 ? ' class="dsr-first"' : '') . '>'
                . ($i === 0 ? '<td class="dsr-name" rowspan="' . $span . '">' . h($r['name']) . (($r['who'] ?? '') !== '' ? '<span class="dsr-who">' . h($r['who']) . '</span>' : '') . '</td>' : '')
                . '<td class="dsr-um">' . h(qty($u['qty'])) . ' ' . h(DspReport::unitText($u['unit'], (float)$u['qty'])) . '</td>'
                . '<td class="num">' . money($u['amount']) . '</td></tr>';
            $n++;
        }
    }
    for ($i = max($n, $rows ? 0 : 1); $i < $pad; $i++) {
        $html .= '<tr class="dsr-pad"><td>&nbsp;</td><td></td><td></td></tr>';
    }
    return $html . '</tbody><tfoot><tr><th colspan="2">Total</th><th class="num">' . money($total) . '</th></tr></tfoot></table>';
};

$collTable = function (array $rows, float $total, int $pad): string {
    $html = '<table class="dsr-table"><colgroup><col class="dsr-w-name"><col class="dsr-w-um"><col class="dsr-w-amt"></colgroup>'
        . '<thead><tr><th>Name</th><th>Payment type</th><th class="num">Amount</th></tr></thead><tbody>';
    if (!$rows) {
        $html .= '<tr class="dsr-empty"><td colspan="3">No collections on this date.</td></tr>';
    }
    foreach ($rows as $r) {
        $html .= '<tr class="dsr-first"><td class="dsr-name">' . h($r['name']) . (($r['who'] ?? '') !== '' ? '<span class="dsr-who">' . h($r['who']) . '</span>' : '') . '</td><td>' . h($r['type']) . '</td><td class="num">' . money($r['amount']) . '</td></tr>';
    }
    for ($i = max(count($rows), $rows ? 0 : 1); $i < $pad; $i++) {
        $html .= '<tr class="dsr-pad"><td>&nbsp;</td><td></td><td></td></tr>';
    }
    return $html . '</tbody><tfoot><tr><th colspan="2">Total</th><th class="num">' . money($total) . '</th></tr></tfoot></table>';
};

/** v18: the post-dated checks received: who paid, the check (bank, number, date), the amount; not in the cash summary */
$pdcTable = function (array $rows, float $total, int $pad): string {
    $html = '<table class="dsr-table dsr-pdc-table"><colgroup><col class="dsr-w-name"><col class="dsr-w-um"><col class="dsr-w-amt"></colgroup>'
        . '<thead><tr><th>Name</th><th>Check</th><th class="num">Amount</th></tr></thead><tbody>';
    if (!$rows) {
        $html .= '<tr class="dsr-empty"><td colspan="3">No post-dated checks received on this date.</td></tr>';
    }
    foreach ($rows as $r) {
        $html .= '<tr class="dsr-first"><td class="dsr-name">' . h($r['name']) . (($r['who'] ?? '') !== '' ? '<span class="dsr-who">' . h($r['who']) . '</span>' : '') . '</td>'
            . '<td class="dsr-chk">' . h(trim($r['bank'] . ' no. ' . $r['check_no'])) . '<span class="dsr-chk-date">Dated ' . h(fdate($r['check_date'])) . '</span></td>'
            . '<td class="num">' . money($r['amount']) . '</td></tr>';
    }
    for ($i = max(count($rows), $rows ? 0 : 1); $i < $pad; $i++) {
        $html .= '<tr class="dsr-pad"><td>&nbsp;</td><td></td><td></td></tr>';
    }
    return $html . '</tbody><tfoot><tr><th colspan="2">Total</th><th class="num">' . money($total) . '</th></tr></tfoot></table>';
};

$sheet = function () use ($data, $rep, $reps, $many, $isAll, $whoText, $s, $logo, $longDate, $salesTable, $collTable, $pdcTable): void {
    $phone = trim((string)($s['company_phone'] ?? ''));
    $email = trim((string)($s['company_email'] ?? ''));
    ?>
<article class="dsr-sheet">
  <header class="dsr-co">
    <?= $logo ?>
    <div class="dsr-co-text">
      <div class="dsr-co-name"><?= h($s['company_name'] ?? '') ?></div>
      <?php if (trim((string)($s['company_address'] ?? '')) !== ''): ?><div><?= h(preg_replace('/\s*\R\s*/', ', ', trim((string)$s['company_address']))) ?></div><?php endif; ?>
      <?php if ($phone !== ''): ?><div>Tel. # <?= h($phone) ?></div><?php endif; ?>
      <?php if ($email !== ''): ?><div>E-mail: <?= h($email) ?></div><?php endif; ?>
    </div>
  </header>
  <div class="dsr-titlebar">
    <h2 class="dsr-title">DSP Sales &amp; Collection Report</h2>
    <dl class="dsr-meta">
      <dt>Date:</dt><dd><?= h($longDate) ?></dd>
      <?php if ($many): ?>
      <dt>DSPs / Sales reps:</dt><dd class="dsr-meta-many"><?= h($whoText) ?><?php if ($isAll): ?><span class="dsr-meta-names"><?= h(implode(', ', array_map(fn($r) => (string)$r['name'], $reps))) ?></span><?php endif; ?></dd>
      <?php else: ?>
      <dt>DSP / Cashier:</dt><dd><?= h($rep['name']) ?><?= $rep['site_name'] !== '' ? '<span>, ' . h($rep['site_name']) . '</span>' : '' ?></dd>
      <?php endif; ?>
    </dl>
  </div>

  <div class="dsr-cols">
    <section class="dsr-box dsr-paid">
      <h3 class="dsr-h">Cash/GCash/Bank Sales</h3>
      <?= $salesTable($data['paid'], $data['paid_total'], 'No cash, GCash or bank sales on this date.', 15) ?>
    </section>
    <div class="dsr-stack">
      <section class="dsr-box dsr-credit">
        <h3 class="dsr-h">Credit Sales</h3>
        <?= $salesTable($data['credit'], $data['credit_total'], 'No credit sales on this date.', 5) ?>
      </section>
      <section class="dsr-box dsr-coll">
        <h3 class="dsr-h">Collection</h3>
        <?= $collTable($data['collections'], $data['collections_total'], 4) ?>
      </section>
      <section class="dsr-box dsr-pdc">
        <h3 class="dsr-h">Post-Dated Checks Received</h3>
        <?= $pdcTable($data['pdc'], $data['pdc_total'], 2) ?>
        <p class="dsr-note">Not yet payments: not in the cash summary. Each is recorded as a collection on its date.</p>
      </section>
    </div>
  </div>

  <?php if ($many): ?>
  <section class="dsr-box dsr-byrep">
    <h3 class="dsr-h">Summary by DSP / Sales Rep</h3>
    <div class="dsr-byrep-scroll">
    <table class="dsr-table dsr-byrep-table">
      <thead><tr><th>Name</th><th class="num">Cash/GCash/Bank sales</th><th class="num">Credit sales</th><th class="num">Collection</th><th class="num">Cash summary</th><th class="num">Post-dated checks</th></tr></thead>
      <tbody>
      <?php foreach ($data['by_rep'] as $b): ?>
        <?php if ($b['txns'] === 0 && abs($b['pdc']) < 0.005): ?>
        <tr class="is-nil"><td class="dsr-name"><?= h($b['name']) ?></td><td class="dsr-nil" colspan="5">No sales or collections on this date</td></tr>
        <?php else: ?>
        <tr><td class="dsr-name" data-label="Name"><?= h($b['name']) ?></td>
          <td class="num" data-label="Cash/GCash/Bank sales"><?= money($b['paid']) ?></td><td class="num" data-label="Credit sales"><?= money($b['credit']) ?></td>
          <td class="num" data-label="Collection"><?= money($b['collection']) ?></td><td class="num" data-label="Cash summary"><?= money($b['remit']) ?></td>
          <td class="num" data-label="Post-dated checks"><?= money($b['pdc']) ?></td></tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th>Total</th><th class="num" data-label="Cash/GCash/Bank sales"><?= money($data['paid_total']) ?></th><th class="num" data-label="Credit sales"><?= money($data['credit_total']) ?></th>
        <th class="num" data-label="Collection"><?= money($data['collections_total']) ?></th><th class="num" data-label="Cash summary"><?= money($data['summary_total']['total']) ?></th>
        <th class="num" data-label="Post-dated checks"><?= money($data['pdc_total']) ?></th></tr></tfoot>
    </table>
    </div>
  </section>
  <?php endif; ?>

  <div class="dsr-cols dsr-foot">
    <section class="dsr-box dsr-sum">
      <h3 class="dsr-h">Cash Summary</h3>
      <table class="dsr-table dsr-sum-table"><colgroup><col class="dsr-w-type"><col><col><col></colgroup>
        <thead><tr><th>Payment type</th><th class="num">Sales</th><th class="num">Collection</th><th class="num">Total</th></tr></thead>
        <tbody>
        <?php foreach ($data['summary'] as $m): ?>
          <tr<?= abs($m['total']) < 0.005 && abs($m['sales']) < 0.005 ? ' class="is-nil"' : '' ?>><td><?= h($m['name']) ?></td>
            <td class="num"><?= money($m['sales'], true) ?></td><td class="num"><?= money($m['collection'], true) ?></td><td class="num"><?= money($m['total'], true) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th>Total</th><th class="num"><?= money($data['summary_total']['sales']) ?></th><th class="num"><?= money($data['summary_total']['collection']) ?></th><th class="num"><?= money($data['summary_total']['total']) ?></th></tr></tfoot>
      </table>
      <?php if ($data['credit_total'] != 0.0): ?><p class="dsr-note">Credit sales of <?= money($data['credit_total']) ?> are charged to the customers' accounts and are not in the cash summary.</p><?php endif; ?>
      <?php if ($data['pdc_total'] != 0.0): ?><p class="dsr-note">Post-dated checks of <?= money($data['pdc_total']) ?> received are not in the cash summary.</p><?php endif; ?>
    </section>
    <section class="dsr-sign">
      <?php if (!$many): ?>
      <div class="dsr-sign-block">
        <div class="dsr-sign-label">Prepared by:</div>
        <div class="dsr-sign-line"><span class="dsr-sign-name"><?= h($rep['name']) ?></span></div>
        <div class="dsr-sign-cap">DSP signature over printed name</div>
      </div>
      <?php elseif (count($reps) <= 3): ?>
      <div class="dsr-sign-block">
        <div class="dsr-sign-label">Prepared by:</div>
        <?php foreach ($reps as $r): ?>
        <div class="dsr-sign-line"><span class="dsr-sign-name"><?= h($r['name']) ?></span></div>
        <div class="dsr-sign-cap">DSP signature over printed name</div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="dsr-sign-block">
        <div class="dsr-sign-label">Prepared by:</div>
        <div class="dsr-sign-line"><span class="dsr-sign-name">&nbsp;</span></div>
        <div class="dsr-sign-cap">Signature over printed name</div>
      </div>
      <?php endif; ?>
      <div class="dsr-sign-block">
        <div class="dsr-sign-label">Cash received by:</div>
        <div class="dsr-sign-line"><span class="dsr-sign-name">&nbsp;</span></div>
        <div class="dsr-sign-cap">Accounting/Finance</div>
      </div>
    </section>
  </div>
</article>
    <?php
};

if ($print) {
    if (!$data) {
        Access::denyPage($pageKey);
    }
    layout_start('DSP Sales & Collection Report', ['bare' => true, 'no_title' => true, 'body_class' => 'dsr-print']);
    echo '<div class="dsr-print-bar no-print"><button type="button" class="btn btn-primary btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Print</button> '
        . '<a class="btn btn-outline-secondary btn-sm" href="' . h(current_url(['print' => null])) . '">Back to the report</a></div>';
    $sheet();
    echo '<script>window.addEventListener("load",function(){setTimeout(function(){window.print()},250)})</script>';
    layout_end();
    return;
}

$actions = '';
if ($data && Access::can($pageKey, 'print')) {
    $actions = btn_link(current_url(['print' => '1', 'dsp' => $dspValue, 'rep_id' => null, 'date' => $date]), 'Print', 'btn-primary', 'printer');
}
layout_start('DSP Sales & Collection Report', ['actions' => $actions]);
?>
<form class="filters row g-2 align-items-end mb-3 dsr-filters" method="get">
  <input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <div class="col-6 col-md-auto"><label class="form-label" for="dsrDate">Date</label><input class="form-control form-control-sm" type="date" id="dsrDate" name="date" value="<?= h($date) ?>" onchange="this.form.submit()"></div>
  <?php if (count($flat) < 2): ?>
  <div class="col-6 col-md-auto"><label class="form-label" for="dsrRep">DSP / cashier</label>
    <select class="form-select form-select-sm" id="dsrRep" name="dsp" data-no-combo disabled>
      <?php if (!$flat): ?><option value="">No DSP or cashier yet</option><?php endif; ?>
      <?php foreach ($choices as $group => $opts): ?><optgroup label="<?= h($group) ?>"><?= options($opts, $dspValue) ?></optgroup><?php endforeach; ?>
    </select>
    <?php if ($dspValue !== ''): ?><input type="hidden" name="dsp" value="<?= h($dspValue) ?>"><?php endif; ?></div>
  <?php else: ?>
  <div class="col-12 col-md-auto dsr-pick"><label class="form-label" id="dsrRepLabel">DSP / cashier and sales rep</label>
    <div class="dropdown">
      <button class="form-select form-select-sm dsr-pick-btn" type="button" id="dsrRep" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-labelledby="dsrRepLabel dsrRep"><span data-dsr-summary><?= h($isAll ? 'All (' . count($reps) . ')' : (count($reps) === 1 ? (string)($flat[array_key_first($reps)] ?? $rep['name']) : count($reps) . ' chosen: ' . implode(', ', array_map(fn($r) => (string)$r['name'], $reps)))) ?></span></button>
      <div class="dropdown-menu dsr-pick-menu" aria-labelledby="dsrRepLabel">
        <label class="dsr-pick-all"><input class="form-check-input" type="checkbox" data-dsr-all<?= $isAll ? ' checked' : '' ?>> <span>All DSPs and sales representatives</span><span class="dsr-pick-count" data-dsr-count></span></label>
        <div class="dsr-pick-list">
        <?php foreach ($choices as $group => $opts): ?>
          <label class="dsr-pick-group"><input class="form-check-input" type="checkbox" data-dsr-group> <span><?= h($group) ?></span></label>
          <div class="dsr-pick-opts">
          <?php foreach ($opts as $v => $label): ?>
            <label class="dsr-pick-opt"><input class="form-check-input" type="checkbox" name="dsp[]" value="<?= h((string)$v) ?>"<?= isset($reps[(string)$v]) ? ' checked' : '' ?>> <span><?= h($label) ?></span></label>
          <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
        </div>
        <div class="dsr-pick-foot"><button type="button" class="btn btn-sm btn-outline-secondary" data-dsr-clear>Clear</button><button class="btn btn-sm btn-primary">Show report</button></div>
      </div>
    </div></div>
  <?php endif; ?>
  <div class="col-12 col-md-auto"><button class="btn btn-sm btn-secondary w-100"><i class="bi bi-arrow-repeat"></i> Refresh</button></div>
</form>
<script>
// v18: the DSPs and sales representatives ticked; All ticks every one, a group heading its group
(function () {
  const box = document.querySelector('.dsr-pick');
  if (!box) return;
  const opts = () => Array.prototype.slice.call(box.querySelectorAll('input[name="dsp[]"]'));
  const all = box.querySelector('[data-dsr-all]');
  function paint() {
    const list = opts(), on = list.filter((x) => x.checked);
    all.checked = on.length === list.length;
    all.indeterminate = on.length > 0 && on.length < list.length;
    box.querySelectorAll('[data-dsr-group]').forEach((g) => {
      const mine = Array.prototype.slice.call(g.closest('label').nextElementSibling.querySelectorAll('input[name="dsp[]"]'));
      const n = mine.filter((x) => x.checked).length;
      g.checked = n === mine.length; g.indeterminate = n > 0 && n < mine.length;
    });
    box.querySelector('[data-dsr-count]').textContent = on.length + ' of ' + list.length;
    const names = on.map((x) => x.closest('label').textContent.trim());
    box.querySelector('[data-dsr-summary]').textContent = !on.length ? 'Choose who to report on'
      : (on.length === list.length ? 'All (' + list.length + ')' : (on.length === 1 ? names[0] : on.length + ' chosen: ' + names.map((n) => n.replace(/\s*\(.*\)$/, '')).join(', ')));
  }
  box.addEventListener('change', (e) => {
    const t = e.target;
    if (t.matches('[data-dsr-all]')) opts().forEach((x) => { x.checked = t.checked; });
    else if (t.matches('[data-dsr-group]')) t.closest('label').nextElementSibling.querySelectorAll('input[name="dsp[]"]').forEach((x) => { x.checked = t.checked; });
    paint();
  });
  box.querySelector('[data-dsr-clear]').addEventListener('click', () => { opts().forEach((x) => { x.checked = false; }); paint(); });
  box.closest('form').addEventListener('submit', (e) => {
    if (!opts().some((x) => x.checked)) { e.preventDefault(); box.querySelector('[data-dsr-summary]').textContent = 'Tick at least one DSP or sales rep'; }
  });
  paint();
})();
</script>
<?php if (!$rep): ?>
  <div class="alert alert-warning"><?= DspReport::ownOnly()
      ? 'Your user is not set as a DSP or cashier. Ask the administrator to link your user to your name on the Sales Rep List.'
      : 'There is no DSP or cashier yet. Add one on the Sales Rep List (type Cashier or Van salesman) and link the site they run.' ?></div>
<?php else: ?>
  <div class="card dsr-card"><?php $sheet(); ?></div>
  <p class="dsr-hint text-muted small no-print">Amounts include VAT. <?php if ($many): ?>The sales and collections of <?= h($isAll ? 'every DSP and sales representative' : implode(', ', $repNames)) ?> together, each line under the name of whose it is, as on each one's own report. <?php elseif ($rep['id']): ?>The sales are those made with <?= h($rep['name']) ?> as the sales rep<?php if ($rep['user_id']): ?> and those keyed by <?= h($rep['user_name'] ?: $rep['name']) ?> at a POS counter, less the returns taken there<?php endif; ?>.<?php else: ?>The sales are those <?= h($rep['name']) ?> keyed at a POS counter, less the returns taken there, and those keyed with no sales rep on them. <?= h($rep['name']) ?> is not on the Sales Rep List yet: add them there (Kind: Cashier) to count the sales made with them as the sales rep too.<?php endif; ?>
    <?php if ($data['txn_count']): ?><?= (int)$data['txn_count'] ?> transaction<?= $data['txn_count'] === 1 ? '' : 's' ?> on this date.<?php endif; ?></p>
<?php endif; ?>
<?php
layout_end();
