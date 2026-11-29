/* G-SMaRT Distribution System - Inventory > Dispatch Allocation (v12, no build step)
 *
 * The dispatch form: what each warehouse has left after the allocations typed (in the unit of the row: crates are
 * counted, the other units share the loose stock by their factor), how much of each DSP's request is allocated,
 * Fill from requests (what is blank, from the warehouses in turn), Clear, and one DSP at a time on a narrow screen.
 */
(function () {
  'use strict';
  const form = document.getElementById('dalForm');
  const grid = document.getElementById('dalGrid');
  const cfgEl = document.getElementById('dalConfig');
  if (!form || !grid || !cfgEl) return;
  let cfg = {};
  try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { cfg = {}; }
  const wh = (cfg.wh || []).map(String);
  const stock = cfg.stock || {}, disp = cfg.disp || {}, units = cfg.units || {};
  const rows = Array.prototype.slice.call(grid.querySelectorAll('tbody tr.dal-row'));
  const num = (v) => { const n = parseFloat(String(v == null ? '' : v).replace(/,/g, '')); return isFinite(n) ? n : 0; };
  const fig = (n) => (Math.round(n * 10000) / 10000).toLocaleString('en-US', { maximumFractionDigits: 4 });
  const unitOf = (iid, uid) => (units[iid] && units[iid][uid]) || { f: 1, crate: 0, whole: 0 };
  // a bigger whole unit (a box of 20 packs, a dozen) shows the whole units left; a bigger measure (a sack of 25 kg), two decimals
  const figU = (v, u) => {
    if (!u.crate && Math.abs((u.f || 1) - 1) > 0.000001) {
      return u.whole && v >= 0 ? fig(Math.floor(v + 0.000001)) : fig(Math.round(v * 100) / 100);
    }
    return fig(v);
  };
  const reqIds = Array.prototype.map.call(grid.querySelectorAll('thead .dal-h-dsp'), (th) => th.dataset.r);
  // the second heading row sticks under the first, whatever the height of the DSPs' headings
  const h1 = grid.querySelector('thead .dal-h1');
  const stick = () => { if (h1) grid.style.setProperty('--dal-h1', h1.offsetHeight + 'px'); };
  window.addEventListener('resize', stick);
  const input = (tr, rid, sid) => tr.querySelector('.dal-c-al[data-r="' + rid + '"] input[data-site="' + sid + '"]');

  /** what each warehouse still has of each item's pools after the allocations typed: [item][site] = {crates, loose} */
  const leftOf = () => {
    const out = {};
    const alloc = {};          // [rid][item][site] = {crates, loose} in base units
    rows.forEach((tr) => {
      const iid = tr.dataset.item, u = unitOf(iid, tr.dataset.uom);
      reqIds.forEach((rid) => {
        wh.forEach((sid) => {
          const inp = input(tr, rid, sid);
          if (!inp) return;
          const q = num(inp.value);
          if (!q) return;
          alloc[rid] = alloc[rid] || {}; alloc[rid][iid] = alloc[rid][iid] || {};
          const c = alloc[rid][iid][sid] = alloc[rid][iid][sid] || { crates: 0, loose: 0 };
          if (u.crate) c.crates += q; else c.loose += q * u.f;
        });
      });
    });
    rows.forEach((tr) => {
      const iid = tr.dataset.item;
      if (out[iid]) return;
      out[iid] = {};
      wh.forEach((sid) => {
        const s = (stock[iid] && stock[iid][sid]) || { crates: 0, loose: 0 };
        let crates = num(s.crates), loose = num(s.loose);
        reqIds.forEach((rid) => {
          const a = alloc[rid] && alloc[rid][iid] && alloc[rid][iid][sid];
          if (!a) return;
          const d = (disp[rid] && disp[rid][iid] && disp[rid][iid][sid]) || { crates: 0, loose: 0 };
          crates -= Math.max(0, a.crates - num(d.crates));
          loose -= Math.max(0, a.loose - num(d.loose));
        });
        out[iid][sid] = { crates, loose };
      });
    });
    return out;
  };
  const leftInUnit = (left, iid, uid, sid) => {
    const u = unitOf(iid, uid), c = left[iid] && left[iid][sid];
    if (!c) return 0;
    return u.crate ? c.crates : c.loose / (u.f || 1);
  };

  const paint = () => {
    const left = leftOf();
    const byReq = {};
    rows.forEach((tr) => {
      const iid = tr.dataset.item, uid = tr.dataset.uom, u = unitOf(iid, uid);
      const unit = tr.querySelector('.dal-c-unit').textContent.trim();
      wh.forEach((sid) => {
        const td = tr.querySelector('[data-left="' + sid + '"]');
        const v = leftInUnit(left, iid, uid, sid);
        td.textContent = figU(v, u);
        td.title = td.textContent !== fig(v) ? fig(v) + ' ' + unit : '';
        td.classList.toggle('is-neg', v < -0.00005);
        td.classList.toggle('is-zero', Math.abs(v) <= 0.00005);
      });
      reqIds.forEach((rid) => {
        const cell = tr.querySelector('.dal-c-req[data-r="' + rid + '"]');
        const want = num(cell.dataset.q);
        let got = 0;
        wh.forEach((sid) => {
          const inp = input(tr, rid, sid);
          if (!inp) return;
          got += num(inp.value);
          const bad = inp.value.trim() !== '' && (num(inp.value) < 0 || (u.whole && Math.abs(num(inp.value) - Math.round(num(inp.value))) > 0.00001));
          inp.classList.toggle('is-invalid', bad);
          inp.classList.toggle('has-q', num(inp.value) > 0);
          inp.title = bad ? 'Allocate whole ' + unit : '';
        });
        if (!want) return;
        cell.classList.toggle('is-short', got < want - 0.00005);
        cell.classList.toggle('is-full', Math.abs(got - want) <= 0.00005);
        cell.classList.toggle('is-more', got > want + 0.00005);
        cell.title = 'Allocated ' + fig(got) + ' of ' + fig(want) + ' ' + unit;
        const t = byReq[rid] = byReq[rid] || {};
        t[unit] = t[unit] || { want: 0, got: 0 };
        t[unit].want += want; t[unit].got += got;
      });
    });
    let all = 0, gotAll = {};
    reqIds.forEach((rid) => {
      const el = grid.querySelector('[data-dal-total="' + rid + '"]');
      const t = byReq[rid] || {};
      if (el) el.textContent = Object.keys(t).map((u) => fig(t[u].got) + ' of ' + fig(t[u].want) + ' ' + u).join(', ') + ' allocated';
      Object.keys(t).forEach((u) => { gotAll[u] = (gotAll[u] || 0) + t[u].got; });
      if (Object.keys(t).some((u) => t[u].got > 0)) all++;
    });
    const sum = form.querySelector('[data-dal-summary]');
    if (sum) {
      const parts = Object.keys(gotAll).filter((u) => gotAll[u] > 0).map((u) => fig(gotAll[u]) + ' ' + u);
      sum.textContent = parts.length ? 'Allocated to ' + all + ' DSP' + (all === 1 ? '' : 's') + ': ' + parts.join(', ') : 'Nothing allocated yet';
    }
  };

  grid.addEventListener('input', (e) => { if (e.target.matches('.dal-c-al input')) paint(); });

  // Fill from requests: what is blank, from the warehouses in turn, as far as their stock goes
  const fill = form.querySelector('[data-dal-fill]');
  if (fill) fill.addEventListener('click', () => {
    rows.forEach((tr) => {
      const iid = tr.dataset.item, uid = tr.dataset.uom, u = unitOf(iid, uid);
      reqIds.forEach((rid) => {
        const cell = tr.querySelector('.dal-c-req[data-r="' + rid + '"]');
        const want = num(cell.dataset.q);
        if (!want) return;
        const inputs = wh.map((sid) => input(tr, rid, sid)).filter(Boolean);
        if (inputs.some((inp) => inp.value.trim() !== '' || inp.readOnly)) return;
        let need = want;
        wh.forEach((sid) => {
          if (need <= 0.00005) return;
          const inp = input(tr, rid, sid);
          if (!inp) return;
          let can = leftInUnit(leftOf(), iid, uid, sid);
          if (u.whole) can = Math.floor(can + 0.00001);
          const take = Math.min(need, Math.max(0, can));
          if (take > 0.00005) { inp.value = fig(take).replace(/,/g, ''); need -= take; }
        });
      });
    });
    paint();
  });
  const clear = form.querySelector('[data-dal-clear]');
  if (clear) clear.addEventListener('click', () => {
    if (!window.confirm('Clear every allocation on the form? Nothing changes until you save.')) return;
    grid.querySelectorAll('.dal-c-al input:not([readonly])').forEach((inp) => { inp.value = ''; });
    paint();
  });

  // one DSP at a time (the first one to start with on a narrow screen)
  const tabs = form.querySelectorAll('[data-dal-show]');
  const show = (rid) => {
    tabs.forEach((b) => { const on = b.dataset.dalShow === rid; b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
    grid.querySelectorAll('[data-r]').forEach((el) => { el.hidden = rid !== '' && el.dataset.r !== rid; });
    grid.classList.toggle('is-one', rid !== '');
    stick();
  };
  tabs.forEach((b) => b.addEventListener('click', () => show(b.dataset.dalShow)));
  if (window.matchMedia && window.matchMedia('(max-width: 767.98px)').matches && reqIds.length > 1) show(reqIds[0]);

  // Enter goes to the next box instead of sending the form
  grid.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' || !e.target.matches('.dal-c-al input')) return;
    e.preventDefault();
    const list = Array.prototype.filter.call(grid.querySelectorAll('.dal-c-al input'), (x) => !x.closest('[hidden]'));
    const i = list.indexOf(e.target);
    if (list[i + 1]) { list[i + 1].focus(); list[i + 1].select(); }
  });

  paint();
  stick();
})();
