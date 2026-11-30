/* G-SMaRT Distribution System - Inventory > Dispatch Requests (v12, no build step)
 *
 * The DSP / cashier dispatch request: finding an item, showing only the items asked for, the totals of each unit
 * at the foot of the table (Kilos, Crates, Packs ...), a line asking for more than the warehouses have left, whole
 * units, and the page reloading with the stock of another date or site.
 */
(function () {
  'use strict';
  const form = document.getElementById('drqForm');
  const grid = document.getElementById('drqGrid');
  if (!form || !grid) return;
  const tbody = grid.querySelector('tbody');
  const foot = grid.querySelector('[data-drq-totals]');
  const find = form.querySelector('[data-drq-find]');
  const only = form.querySelector('[data-drq-only]');
  // v14: "Do not show items with zero balance", ticked unless this browser was told otherwise
  const nonzero = form.querySelector('[data-drq-nonzero]');
  if (nonzero) {
    try { const kept = localStorage.getItem('drq.nonzero'); if (kept !== null) nonzero.checked = kept === '1'; } catch (e) { /* no storage */ }
  }
  const empty = form.querySelector('[data-drq-empty]');
  const summary = form.querySelector('[data-drq-summary]');
  const rows = Array.prototype.slice.call(tbody.querySelectorAll('tr.drq-row'));
  const num = (v) => { const n = parseFloat(String(v == null ? '' : v).replace(/,/g, '')); return isFinite(n) ? n : 0; };
  const fig = (n) => {
    const r = Math.round(n * 10000) / 10000;
    return r.toLocaleString('en-US', { maximumFractionDigits: 4 });
  };
  const esc = (t) => String(t == null ? '' : t).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const whCount = grid.querySelectorAll('thead .drq-h2 th').length;
  const unitName = (u) => ({ kg: 'Kilos', crates: 'Crates', sacks: 'Sacks', pack: 'Packs', pc: 'Pieces', box: 'Boxes', sack: 'Sacks of 25 kg', dz: 'Dozens', bundle: 'Bundles', L: 'Liters' }[u] || (u.charAt(0).toUpperCase() + u.slice(1)));

  /** a line asking for more than is left, or for part of a crate / box */
  const check = (tr) => {
    const inp = tr.querySelector('.drq-c-req input');
    const q = num(inp.value);
    const bal = num(tr.querySelector('.drq-c-bal').dataset.v);
    const whole = inp.dataset.whole === '1';
    const bad = inp.value.trim() !== '' && (q < 0 || isNaN(parseFloat(inp.value.replace(/,/g, ''))) || (whole && Math.abs(q - Math.round(q)) > 0.00001));
    inp.classList.toggle('is-invalid', bad);
    inp.title = bad ? (whole ? 'Type whole ' + tr.dataset.unit : 'Type a quantity') : '';
    const over = q > 0 && q > bal + 0.00005;
    tr.classList.toggle('is-over', over);
    tr.classList.toggle('is-asked', q > 0);
    tr.querySelector('.drq-over').hidden = !over;
  };

  /**
   * the totals of each unit, at the foot of the table, and the summary beside the button. A bigger unit (a box of 20
   * packs, a sack of 25 kg, a dozen) is the same stock as its base unit counted again: its line shows only what is
   * requested in it, and only when something is
   */
  const totals = () => {
    const by = {}, order = [];
    rows.forEach((tr) => {
      const u = tr.dataset.unit;
      if (!by[u]) { by[u] = { wh: new Array(whCount).fill(0), total: 0, sub: 0, bal: 0, req: 0, big: true }; order.push(u); }
      const t = by[u];
      if (tr.dataset.big !== '1') t.big = false;
      tr.querySelectorAll('td.drq-c-wh').forEach((td, i) => { t.wh[i] += num(td.dataset.v); });
      t.total += num(tr.querySelector('.drq-c-total').dataset.v);
      t.sub += num(tr.querySelector('.drq-c-sub').dataset.v);
      t.bal += num(tr.querySelector('.drq-c-bal').dataset.v);
      t.req += num(tr.querySelector('.drq-c-req input').value);
    });
    // kilos and crates first, as on the paper form, then the other base units, then the bigger units asked for
    // (crates, then sacks: the containers of weight that varies, counted one by one)
    order.sort((a, b) => { const r = (u) => (u === 'kg' ? 0 : (u === 'crates' ? 1 : (u === 'sacks' ? 1.5 : (by[u].big ? 3 : 2)))); return r(a) - r(b) || a.localeCompare(b); });
    const shown = order.filter((u) => !by[u].big || by[u].req > 0);
    const dash = '<span class="drq-tot-na" title="Counted in the base unit">-</span>';
    foot.innerHTML = shown.map((u, i) => {
      const t = by[u];
      const cell = (v) => (t.big ? dash : fig(v));
      return '<tr class="drq-tot' + (i === 0 ? ' is-first' : '') + (t.big ? ' is-big' : '') + '"><th class="drq-c-item">' + (i === 0 ? 'Totals' : '') + '</th><th class="drq-c-unit">' + esc(unitName(u)) + '</th>'
        + t.wh.map((v) => '<td class="num drq-c-wh">' + cell(v) + '</td>').join('')
        + '<td class="num drq-c-total" data-label="Total">' + cell(t.total) + '</td><td class="num drq-c-sub" data-label="Submitted request">' + cell(t.sub) + '</td>'
        + '<td class="num drq-c-bal' + (!t.big && t.bal < -0.00005 ? ' is-neg' : '') + '" data-label="Available balance">' + cell(t.bal) + '</td>'
        + '<td class="num drq-c-req" data-label="Place request"><strong>' + fig(t.req) + '</strong> <small>' + esc(u) + '</small></td></tr>';
    }).join('');
    const items = {};
    const parts = [];
    rows.forEach((tr) => { if (num(tr.querySelector('.drq-c-req input').value) > 0) items[tr.dataset.item] = 1; });
    order.forEach((u) => { if (by[u].req > 0) parts.push(fig(by[u].req) + ' ' + u); });
    const n = Object.keys(items).length;
    summary.textContent = n ? n + (n === 1 ? ' item: ' : ' items: ') + parts.join(', ') : 'Nothing requested yet';
  };

  /** find an item, and show only the items asked for */
  const filter = () => {
    const q = find ? find.value.trim().toLowerCase() : '';
    const words = q ? q.split(/\s+/) : [];
    const mine = only && only.checked;
    const noZero = nonzero && nonzero.checked;
    let shown = 0;
    const byItem = {}, hasBal = {};
    rows.forEach((tr) => {
      const text = tr.dataset.find || '';
      if (!(tr.dataset.item in byItem)) { byItem[tr.dataset.item] = false; hasBal[tr.dataset.item] = false; }
      if (num(tr.querySelector('.drq-c-req input').value) > 0) byItem[tr.dataset.item] = true;
      // an item has a balance when any of its units has something left to request
      const bal = tr.querySelector('.drq-c-bal');
      if (bal && num(bal.dataset.v) > 0.00005) hasBal[tr.dataset.item] = true;
      tr._match = words.every((w) => text.indexOf(w) >= 0);
    });
    let cat = null, catShown = 0;
    const closeCat = () => { if (cat) cat.hidden = catShown === 0; };
    Array.prototype.forEach.call(tbody.children, (tr) => {
      if (tr.hasAttribute('data-cat')) { closeCat(); cat = tr; catShown = 0; return; }
      const asked = byItem[tr.dataset.item];
      const show = tr._match && (!mine || asked) && (!noZero || asked || hasBal[tr.dataset.item]);
      tr.hidden = !show;
      if (show) { shown++; catShown++; }
    });
    closeCat();
    if (empty) {
      empty.hidden = shown > 0;
      empty.textContent = mine && !words.length ? 'Nothing requested yet: type the quantities in Place request.'
        : (noZero && !words.length ? 'No item has a balance left to request. Untick "Do not show items with zero balance" to see every item.'
          : (noZero ? 'No item with a balance matches. Untick "Do not show items with zero balance" to look among every item.' : 'No item matches.'));
    }
  };

  tbody.addEventListener('input', (e) => {
    const tr = e.target.closest('tr.drq-row');
    if (!tr) return;
    check(tr);
    totals();
  });
  if (find) {
    find.addEventListener('input', filter);
    find.addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
  }
  if (only) only.addEventListener('change', filter);
  if (nonzero) {
    nonzero.addEventListener('change', () => {
      try { localStorage.setItem('drq.nonzero', nonzero.checked ? '1' : '0'); } catch (e) { /* no storage */ }
      filter();
    });
  }

  // Enter moves to the next request box instead of sending the form
  tbody.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' || !e.target.matches('.drq-c-req input')) return;
    e.preventDefault();
    const list = rows.filter((tr) => !tr.hidden).map((tr) => tr.querySelector('.drq-c-req input'));
    const i = list.indexOf(e.target);
    if (i >= 0 && list[i + 1]) { list[i + 1].focus(); list[i + 1].select(); }
  });

  // another date or site: the page reloads with its stock and the requests of the other DSPs; the quantities typed
  // are kept in the browser for a moment and put back when the same form for that date and site opens
  const reloadUrl = form.dataset.reload;
  const dateEl = form.querySelector('[name="request_date"]');
  const siteEl = form.querySelector('[name="site_id"]');
  form.querySelectorAll('[data-drq-reload]').forEach((el) => {
    el.addEventListener('change', () => {
      const vals = {};
      rows.forEach((tr) => { const inp = tr.querySelector('.drq-c-req input'); if (inp.value.trim() !== '') vals[inp.name] = inp.value; });
      try { sessionStorage.setItem('drq.keep', JSON.stringify({ at: Date.now(), date: dateEl.value, site: siteEl.value, vals })); } catch (e) { /* storage off */ }
      const params = new URLSearchParams();
      if (dateEl.value) params.set('request_date', dateEl.value);
      if (siteEl.value) params.set('site_id', siteEl.value);
      window.location.href = reloadUrl + '&' + params.toString();
    });
  });
  try {
    const kept = JSON.parse(sessionStorage.getItem('drq.keep') || 'null');
    sessionStorage.removeItem('drq.keep');
    if (kept && Date.now() - kept.at < 60000 && kept.date === dateEl.value && kept.site === siteEl.value) {
      Object.keys(kept.vals || {}).forEach((name) => {
        const inp = Array.prototype.find.call(form.querySelectorAll('.drq-c-req input'), (x) => x.name === name);
        if (inp && inp.value.trim() === '') inp.value = kept.vals[name];
      });
    }
  } catch (e) { /* storage off */ }

  rows.forEach(check);
  totals();
  filter();
})();
