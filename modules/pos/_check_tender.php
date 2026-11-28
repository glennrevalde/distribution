<?php
declare(strict_types=1);

/**
 * v10: the Check payment option of the POS Register and the FB POS: under the Check amount, the check's date, number and
 * bank, as on "Customer paying an account balance". A sale takes goods out of stock, so only a check dated today or
 * earlier is accepted (a post-dated check pays an account balance instead), and only from a customer on the list.
 * Needs: $m (the payment type). The first call also defines window.PosCheck, used by the page's script to send and check
 * the details with the tenders.
 */
$pcFirst = empty($GLOBALS['POS_CHECK_TENDER']);
$GLOBALS['POS_CHECK_TENDER'] = true;
$pcId = (int)$m['id'];
?>
<div class="pos-chk" data-chk-for="<?= $pcId ?>" data-today="<?= h(today()) ?>" hidden>
  <div class="pos-chk-grid">
    <label class="pos-chk-f"><span>Check date</span>
      <input class="form-control form-control-sm" type="date" data-chk="date" value="<?= h(today()) ?>" aria-label="Check date"></label>
    <label class="pos-chk-f"><span>Check number</span>
      <input class="form-control form-control-sm" data-chk="no" maxlength="40" inputmode="numeric" autocomplete="off" aria-label="Check number"></label>
    <label class="pos-chk-f pos-chk-bank"><span>Bank</span>
      <input class="form-control form-control-sm" data-chk="bank" maxlength="80" list="posChkBanks" autocomplete="off" aria-label="Bank"></label>
  </div>
  <div class="pos-chk-note" data-chk-note>Dated today or earlier, from the customer chosen above. A post-dated check pays an account balance instead.</div>
</div>
<?php if ($pcFirst): ?>
<datalist id="posChkBanks"><?php foreach (PayTypes::bankNames() as $bn): ?><option value="<?= h($bn) ?>"><?php endforeach; ?></datalist>
<script>
// v10: the details of a check given for a sale, sent with its tender and checked before the sale is completed
window.PosCheck = (function () {
  const n = (v) => (window.AppFmt ? AppFmt.num(v) : parseFloat(String(v || '').replace(/,/g, '')) || 0);
  const boxes = () => Array.from(document.querySelectorAll('.pos-chk[data-chk-for]'));
  const box = (mid) => document.querySelector('.pos-chk[data-chk-for="' + mid + '"]');
  const amountOf = (b) => { const a = document.querySelector('.tender-amt[data-method="' + b.dataset.chkFor + '"]'); return a ? n(a.value) : 0; };
  const val = (b, k) => { const i = b.querySelector('[data-chk="' + k + '"]'); return i ? i.value.trim() : ''; };
  function paint(b) {
    const note = b.querySelector('[data-chk-note]');
    const late = val(b, 'date') > b.dataset.today;
    b.classList.toggle('is-late', late);
    note.textContent = late
      ? 'A post-dated check is not accepted for a sale. Take a check dated today or earlier, or receive this one under Customer paying an account balance.'
      : 'Dated today or earlier, from the customer chosen above. A post-dated check pays an account balance instead.';
  }
  function sync() { boxes().forEach((b) => { b.hidden = amountOf(b) <= 0; paint(b); }); }
  document.addEventListener('input', (e) => {
    if (e.target.matches('.tender-amt')) sync();
    const b = e.target.closest('.pos-chk');
    if (b) paint(b);
  });
  document.addEventListener('change', (e) => { const b = e.target.closest('.pos-chk'); if (b) paint(b); });
  return {
    sync,
    // what goes with the tender of a check
    of(mid) { const b = box(mid); return b ? { chk_date: val(b, 'date'), chk_no: val(b, 'no'), chk_bank: val(b, 'bank') } : {}; },
    // what is missing before the sale can be completed ('' when nothing)
    error(customerId) {
      for (const b of boxes()) {
        if (amountOf(b) <= 0) continue;
        if (!customerId) return 'Choose the customer paying by check: a check is taken from a customer on the list.';
        if (!val(b, 'date')) return 'Enter the check date.';
        if (val(b, 'date') > b.dataset.today) return 'Only a check dated today or earlier is accepted for a sale. A post-dated check can pay an account balance.';
        if (!val(b, 'no')) return 'Enter the check number.';
        if (!val(b, 'bank')) return 'Enter the bank the check is drawn on.';
      }
      return '';
    },
    // a sale that came back (a question, or an error): the details typed before
    restore(t) {
      const b = box(t.method_id);
      if (!b) return;
      [['date', 'chk_date'], ['no', 'chk_no'], ['bank', 'chk_bank']].forEach(([k, f]) => { const i = b.querySelector('[data-chk="' + k + '"]'); if (i && t[f]) i.value = t[f]; });
    },
    // the first box missing a detail, to put the cursor in
    focus() {
      for (const b of boxes()) {
        if (amountOf(b) <= 0) continue;
        for (const k of ['date', 'no', 'bank']) { const i = b.querySelector('[data-chk="' + k + '"]'); if (i && (!i.value.trim() || (k === 'date' && i.value > b.dataset.today))) { i.focus(); return; } }
      }
    },
  };
})();
</script>
<?php endif; ?>
