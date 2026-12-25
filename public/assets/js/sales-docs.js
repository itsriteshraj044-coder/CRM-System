/* Quotes & invoices form: dynamic line items, product price prefill, live totals, client picker autofill.
   The preview mirrors the server formula (line = qty x price - discount; tax on the discounted amount),
   but the server always recomputes the amounts on save. */
(function () {
  'use strict';
  const form = document.querySelector('[data-sd-form]');
  if (!form) return;
  const body = form.querySelector('[data-lines]');
  const tpl = document.getElementById('sd-line-tpl');
  const currencyInput = form.querySelector('[data-currency]');
  let nextIndex = body.querySelectorAll('tr').length;

  const num = (v) => { const n = parseFloat(v); return isFinite(n) ? n : 0; };
  const r2 = (n) => Math.round((n + Number.EPSILON) * 100) / 100;
  const field = (tr, f) => tr.querySelector('[data-f="' + f + '"]');
  function fmt(n) {
    const cur = (currencyInput && currencyInput.value || '').trim().toUpperCase();
    if (/^[A-Z]{3}$/.test(cur)) {
      try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur }).format(n); } catch (e) { /* unknown code */ }
    }
    return (cur ? cur + ' ' : '') + n.toFixed(2);
  }

  function recalc() {
    let sub = 0, disc = 0, tax = 0;
    body.querySelectorAll('tr').forEach((tr) => {
      const gross = r2(num(field(tr, 'quantity').value) * num(field(tr, 'unit_price').value));
      const lineDisc = r2(gross * Math.min(100, Math.max(0, num(field(tr, 'discount_pct').value))) / 100);
      const net = r2(gross - lineDisc);
      const lineTax = r2(net * Math.min(100, Math.max(0, num(field(tr, 'tax_pct').value))) / 100);
      sub += gross; disc += lineDisc; tax += lineTax;
      tr.querySelector('[data-amount]').textContent = fmt(net);
    });
    const set = (k, v) => { const el = form.querySelector('[data-total="' + k + '"]'); if (el) el.textContent = fmt(r2(v)); };
    set('subtotal', sub);
    set('discount', -disc);
    set('tax', tax);
    set('total', sub - disc + tax);
  }

  function autosize(t) { t.style.height = 'auto'; t.style.height = Math.max(40, t.scrollHeight + 2) + 'px'; }

  function addLine(focus) {
    body.insertAdjacentHTML('beforeend', tpl.innerHTML.replace(/__i__/g, String(nextIndex++)));
    const tr = body.lastElementChild;
    if (window.lucide) window.lucide.createIcons();
    const first = tr.querySelector('select, textarea');
    if (first && focus !== false) first.focus();
    recalc();
  }

  body.addEventListener('input', (e) => {
    if (e.target.tagName === 'TEXTAREA') autosize(e.target);
    recalc();
  });
  body.addEventListener('change', (e) => {
    if (!e.target.matches('[data-product]')) return;
    const opt = e.target.selectedOptions[0];
    const tr = e.target.closest('tr');
    if (opt && opt.value) {
      if (opt.dataset.price !== '') field(tr, 'unit_price').value = opt.dataset.price;
      const desc = tr.querySelector('textarea');
      if (desc && desc.value.trim() === '') { desc.value = opt.textContent.trim(); autosize(desc); }
    }
    recalc();
  });
  body.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-remove-line]');
    if (!btn) return;
    const tr = btn.closest('tr');
    if (body.querySelectorAll('tr').length > 1) {
      tr.remove();
    } else {
      tr.querySelectorAll('input, textarea').forEach((i) => { i.value = i.dataset.f === 'quantity' ? '1' : (i.dataset.f ? '0' : ''); });
      tr.querySelectorAll('select').forEach((s) => { s.value = ''; });
    }
    recalc();
  });
  form.querySelector('[data-add-line]').addEventListener('click', addLine);
  if (currencyInput) currencyInput.addEventListener('input', recalc);

  // Picking a customer or a deal fills the empty contact / company / customer pickers with its links.
  form.addEventListener('change', (e) => {
    if (!['customer_id', 'deal_id', 'contact_id'].includes(e.target.name)) return;
    const opt = e.target.selectedOptions[0];
    if (!opt || !opt.value) return;
    [['customer', 'customer_id'], ['contact', 'contact_id'], ['company', 'company_id']].forEach(([key, name]) => {
      const value = opt.dataset[key];
      const select = form.querySelector('select[name="' + name + '"]');
      if (value && select && select !== e.target && !select.value && select.querySelector('option[value="' + value + '"]')) select.value = value;
    });
  });

  if (!body.querySelector('tr')) addLine(false);
  body.querySelectorAll('textarea').forEach(autosize);
  recalc();
})();
