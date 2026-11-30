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
 */
$pageKey = 'rpt.dsp_sales_collection';
$date = gdate('date') ?: today();
// v13: every DSP to choose from, by group: van salesmen and cashiers, the other sales representatives, and the POS
// users not on the Sales Rep List yet ("u9"); a cashier without the cashier reports has only themselves
$choices = DspReport::choices();
$flat = DspReport::flat($choices);
$dspValue = (string)(g('dsp') ?? '');
if ($dspValue === '' && gint('rep_id')) {
    $dspValue = (string)gint('rep_id');
}
if (!isset($flat[$dspValue])) {
    $own = DspReport::own();
    $dspValue = $own !== '' && isset($flat[$own]) ? $own : (string)(array_key_first($flat) ?? '');
}
$rep = $dspValue !== '' ? DspReport::pick($dspValue) : null;
$print = g('print') === '1';
if ($print) {
    Access::require($pageKey, 'print');
}
$data = $rep ? DspReport::build($rep, $date) : null;
if ($rep) {
    Audit::log($print ? 'print' : 'view', 'pos', 'report', null, 'DSP Sales & Collection Report: ' . $rep['name'] . ', ' . fdate($date), ['page_key' => $pageKey]);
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
                . ($i === 0 ? '<td class="dsr-name" rowspan="' . $span . '">' . h($r['name']) . '</td>' : '')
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
        $html .= '<tr class="dsr-first"><td class="dsr-name">' . h($r['name']) . '</td><td>' . h($r['type']) . '</td><td class="num">' . money($r['amount']) . '</td></tr>';
    }
    for ($i = max(count($rows), $rows ? 0 : 1); $i < $pad; $i++) {
        $html .= '<tr class="dsr-pad"><td>&nbsp;</td><td></td><td></td></tr>';
    }
    return $html . '</tbody><tfoot><tr><th colspan="2">Total</th><th class="num">' . money($total) . '</th></tr></tfoot></table>';
};

$sheet = function () use ($data, $rep, $s, $logo, $longDate, $salesTable, $collTable): void {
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
      <dt>DSP / Cashier:</dt><dd><?= h($rep['name']) ?><?= $rep['site_name'] !== '' ? '<span>, ' . h($rep['site_name']) . '</span>' : '' ?></dd>
    </dl>
  </div>

  <div class="dsr-cols">
    <section class="dsr-box dsr-paid">
      <h3 class="dsr-h">Cash/GCash/Bank Sales</h3>
      <?= $salesTable($data['paid'], $data['paid_total'], 'No cash, GCash or bank sales on this date.', 16) ?>
    </section>
    <div class="dsr-stack">
      <section class="dsr-box dsr-credit">
        <h3 class="dsr-h">Credit Sales</h3>
        <?= $salesTable($data['credit'], $data['credit_total'], 'No credit sales on this date.', 7) ?>
      </section>
      <section class="dsr-box dsr-coll">
        <h3 class="dsr-h">Collection</h3>
        <?= $collTable($data['collections'], $data['collections_total'], 5) ?>
      </section>
    </div>
  </div>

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
    </section>
    <section class="dsr-sign">
      <div class="dsr-sign-block">
        <div class="dsr-sign-label">Prepared by:</div>
        <div class="dsr-sign-line"><span class="dsr-sign-name"><?= h($rep['name']) ?></span></div>
        <div class="dsr-sign-cap">DSP signature over printed name</div>
      </div>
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
  <div class="col-6 col-md-auto"><label class="form-label" for="dsrRep">DSP / cashier</label>
    <select class="form-select form-select-sm" id="dsrRep" name="dsp" data-no-combo onchange="this.form.submit()"<?= count($flat) < 2 ? ' disabled' : '' ?>>
      <?php if (!$flat): ?><option value="">No DSP or cashier yet</option><?php endif; ?>
      <?php foreach ($choices as $group => $opts): ?><optgroup label="<?= h($group) ?>"><?= options($opts, $dspValue) ?></optgroup><?php endforeach; ?>
    </select>
    <?php if (count($flat) < 2 && $dspValue !== ''): ?><input type="hidden" name="dsp" value="<?= h($dspValue) ?>"><?php endif; ?></div>
  <div class="col-12 col-md-auto"><button class="btn btn-sm btn-secondary w-100"><i class="bi bi-arrow-repeat"></i> Refresh</button></div>
</form>
<?php if (!$rep): ?>
  <div class="alert alert-warning"><?= DspReport::ownOnly()
      ? 'Your user is not set as a DSP or cashier. Ask the administrator to link your user to your name on the Sales Rep List.'
      : 'There is no DSP or cashier yet. Add one on the Sales Rep List (type Cashier or Van salesman) and link the site they run.' ?></div>
<?php else: ?>
  <div class="card dsr-card"><?php $sheet(); ?></div>
  <p class="dsr-hint text-muted small no-print">Amounts include VAT. <?php if ($rep['id']): ?>The sales are those made with <?= h($rep['name']) ?> as the sales rep<?php if ($rep['user_id']): ?> and those keyed by <?= h($rep['user_name'] ?: $rep['name']) ?> at a POS counter, less the returns taken there<?php endif; ?>.<?php else: ?>The sales are those <?= h($rep['name']) ?> keyed at a POS counter, less the returns taken there, and those keyed with no sales rep on them. <?= h($rep['name']) ?> is not on the Sales Rep List yet: add them there (Kind: Cashier) to count the sales made with them as the sales rep too.<?php endif; ?>
    <?php if ($data['txn_count']): ?><?= (int)$data['txn_count'] ?> transaction<?= $data['txn_count'] === 1 ? '' : 's' ?> on this date.<?php endif; ?></p>
<?php endif; ?>
<?php
layout_end();
