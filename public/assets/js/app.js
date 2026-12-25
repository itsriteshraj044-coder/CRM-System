/* NexaCRM front-end runtime (no build step). */
(function () {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const csrf = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  const BASE = (document.querySelector('meta[name="app-url"]') || {}).content || '';

  // ---------- fetch helper ----------
  async function api(url, opts = {}) {
    const headers = Object.assign({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrf() }, opts.headers || {});
    let body = opts.body;
    if (body && !(body instanceof FormData) && typeof body === 'object') { headers['Content-Type'] = 'application/json'; body = JSON.stringify(body); }
    const res = await fetch(url, Object.assign({}, opts, { headers, body, credentials: 'same-origin' }));
    let data = null;
    try { data = await res.json(); } catch (e) { data = null; }
    if (!res.ok) { const err = new Error((data && data.message) || ('Request failed (' + res.status + ')')); err.data = data; err.status = res.status; throw err; }
    return data;
  }

  // ---------- toasts ----------
  function toast(message, type = '') {
    let box = $('.toasts');
    if (!box) { box = document.createElement('div'); box.className = 'toasts'; document.body.appendChild(box); }
    const t = document.createElement('div');
    t.className = 'toast ' + type;
    t.textContent = message;
    box.appendChild(t);
    setTimeout(() => { t.style.opacity = '0'; t.style.transition = 'opacity .3s'; setTimeout(() => t.remove(), 300); }, 3800);
  }

  // ---------- theme ----------
  function applyTheme(theme) {
    if (theme === 'system') document.documentElement.removeAttribute('data-theme');
    else document.documentElement.setAttribute('data-theme', theme);
    try { localStorage.setItem('theme', theme); } catch (e) {}
    document.dispatchEvent(new CustomEvent('themechange'));
  }
  function currentTheme() {
    const attr = document.documentElement.getAttribute('data-theme');
    if (attr) return attr;
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }

  // ---------- modals ----------
  function openModal(id) { const m = document.getElementById(id); if (m) { m.classList.add('open'); const f = m.querySelector('input:not([type=hidden]),select,textarea'); if (f) setTimeout(() => f.focus(), 50); } }
  function closeModal(m) { (m.closest ? m.closest('.modal-backdrop') : m).classList.remove('open'); }

  // ---------- confirm (custom, non-blocking) ----------
  function confirmDialog(message, onYes, danger = true) {
    let m = document.getElementById('confirm-modal');
    if (!m) {
      m = document.createElement('div');
      m.className = 'modal-backdrop'; m.id = 'confirm-modal';
      m.innerHTML = '<div class="modal sm"><div class="modal-body"><h3 style="margin-bottom:8px">Are you sure?</h3><p class="muted cm-msg"></p></div><div class="modal-foot"><button class="btn cm-no" type="button">Cancel</button><button class="btn cm-yes" type="button">Confirm</button></div></div>';
      document.body.appendChild(m);
    }
    $('.cm-msg', m).textContent = message;
    const yes = $('.cm-yes', m);
    yes.className = 'btn cm-yes ' + (danger ? 'btn-danger' : 'btn-primary');
    const close = () => m.classList.remove('open');
    $('.cm-no', m).onclick = close;
    yes.onclick = () => { close(); onYes(); };
    m.classList.add('open');
  }

  // ---------- charts ----------
  function chartColors() {
    const s = getComputedStyle(document.documentElement);
    const v = n => s.getPropertyValue(n).trim();
    // Ink + lime first (the signature pair), then muted supporting colours.
    const palette = [v('--text') || '#151618', v('--lime-2') || '#d6e956', '#b6bbb1', '#2f80d1', '#e2483d', '#d98a0b', '#1f9d6b', '#8c6be0', '#e1306c', '#14a3a3', '#6b7068', '#1877f2'];
    return { text: v('--text-2'), grid: v('--border-strong'), primary: v('--primary'), surface: v('--card') || v('--surface'), palette };
  }
  const charts = [];
  function renderCharts(root = document) {
    if (!window.Chart) return;
    $$('canvas[data-chart]', root).forEach(cv => {
      if (cv._chart) cv._chart.destroy();
      const cfg = JSON.parse(cv.dataset.chart);
      const c = chartColors();
      const type = cfg.type || 'line';
      const datasets = (cfg.datasets || []).map((d, i) => {
        const PALETTE = c.palette;
        const color = d.color || (type === 'doughnut' || type === 'pie' || type === 'polarArea' ? null : PALETTE[i % PALETTE.length]);
        const base = {
          borderWidth: type === 'line' ? 2.5 : 0, tension: .4, pointRadius: type === 'line' ? 0 : undefined, pointHoverRadius: 6,
          pointBackgroundColor: '#fff', pointBorderWidth: 3, borderRadius: type === 'bar' ? 999 : 0, borderSkipped: false,
          maxBarThickness: 34, categoryPercentage: .62, barPercentage: .9,
        };
        if (type === 'doughnut' || type === 'pie' || type === 'polarArea') {
          return Object.assign(base, d, { backgroundColor: d.colors || PALETTE, borderWidth: 3, borderRadius: 8, borderColor: c.surface, spacing: 1 });
        }
        return Object.assign(base, d, {
          borderColor: color, backgroundColor: type === 'line' ? color + '22' : (d.colors || color), fill: type === 'line' && d.fill !== false,
        });
      });
      const isRound = ['doughnut', 'pie', 'polarArea'].includes(type);
      cv._chart = new Chart(cv, {
        type,
        data: { labels: cfg.labels || [], datasets },
        options: {
          responsive: true, maintainAspectRatio: false, indexAxis: cfg.horizontal ? 'y' : 'x',
          cutout: type === 'doughnut' ? '58%' : undefined,
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { display: isRound || datasets.length > 1, position: isRound ? 'right' : 'top', align: 'start', labels: { color: c.text, usePointStyle: true, pointStyle: 'circle', boxWidth: 7, boxHeight: 7, padding: 16, font: { size: 12.5, family: 'Manrope', weight: '500' } } },
            tooltip: { backgroundColor: '#151618', padding: 12, cornerRadius: 14, titleFont: { weight: '700', family: 'Manrope' }, bodyFont: { family: 'Manrope' }, usePointStyle: true, boxPadding: 4 },
          },
          scales: isRound ? {} : {
            x: { stacked: !!cfg.stacked, grid: { display: false }, ticks: { color: c.text, font: { size: 11.5, family: 'Manrope', weight: '500' }, maxRotation: 0, autoSkip: true }, border: { display: false } },
            y: { stacked: !!cfg.stacked, beginAtZero: true, grid: { color: c.grid, drawTicks: false }, ticks: { color: c.text, font: { size: 11.5, family: 'Manrope' }, precision: 0, padding: 10 }, border: { display: false, dash: [4, 5] } },
          },
        },
      });
      charts.push(cv._chart);
    });
  }

  // ---------- inbox unread badge (topbar) ----------
  async function loadInboxUnread() {
    const btn = $('#inbox-btn'), dot = $('#inbox-dot'); if (!btn || !dot) return;
    try {
      const data = await api(btn.dataset.unreadUrl);
      const n = Number(data.threads) || 0;
      dot.textContent = n > 99 ? '99+' : n; dot.classList.toggle('hidden', !n);
      btn.title = n ? 'Inbox: ' + n + ' unread conversation' + (n === 1 ? '' : 's') : 'Inbox';
    } catch (e) { /* silent */ }
  }

  // ---------- notifications ----------
  async function loadNotifications() {
    const menu = $('#notif-menu'); if (!menu) return;
    try {
      const data = await api(BASE + '/notifications/feed');
      const dot = $('#notif-dot');
      if (dot) { dot.textContent = data.unread > 99 ? '99+' : data.unread; dot.classList.toggle('hidden', !data.unread); }
      const list = $('#notif-list');
      if (!list) return;
      list.innerHTML = '';
      if (!data.items.length) { list.innerHTML = '<div class="empty small" style="padding:28px">You\'re all caught up 🎉</div>'; return; }
      data.items.forEach(n => {
        const a = document.createElement('a');
        a.className = 'notif-item' + (n.read_at ? '' : ' unread');
        a.href = BASE + '/notifications/' + n.id + '/open';
        const t = document.createElement('div'); t.className = 't'; t.textContent = n.title;
        const b = document.createElement('div'); b.className = 'b'; b.textContent = n.body || '';
        const m = document.createElement('div'); m.className = 'xs subtle'; m.textContent = n.ago;
        a.append(t, b, m); list.appendChild(a);
      });
    } catch (e) { /* silent */ }
  }

  // ---------- global search ----------
  function initSearch() {
    const input = $('#global-search'); if (!input) return;
    const box = $('#search-results');
    let timer = null, idx = -1;
    const render = (data) => {
      box.innerHTML = '';
      let any = false;
      Object.entries(data.groups || {}).forEach(([group, items]) => {
        if (!items.length) return; any = true;
        const g = document.createElement('div'); g.className = 'group'; g.textContent = group; box.appendChild(g);
        items.forEach(it => {
          const a = document.createElement('a'); a.href = it.url;
          const s = document.createElement('div');
          const t = document.createElement('div'); t.textContent = it.title; t.style.fontWeight = '550';
          const sub = document.createElement('div'); sub.className = 'xs subtle'; sub.textContent = it.sub || '';
          s.append(t, sub); a.appendChild(s); box.appendChild(a);
        });
      });
      if (!any) box.innerHTML = '<div class="small subtle" style="padding:12px">No matches</div>';
      box.classList.remove('hidden'); idx = -1;
    };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) { box.classList.add('hidden'); return; }
      timer = setTimeout(() => api(BASE + '/search?q=' + encodeURIComponent(q)).then(render).catch(() => {}), 220);
    });
    input.addEventListener('keydown', (e) => {
      const links = $$('a', box);
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault(); idx = Math.max(0, Math.min(links.length - 1, idx + (e.key === 'ArrowDown' ? 1 : -1)));
        links.forEach((l, i) => l.classList.toggle('focus', i === idx));
      } else if (e.key === 'Enter' && links[idx]) { e.preventDefault(); location.href = links[idx].href; }
      else if (e.key === 'Escape') { box.classList.add('hidden'); input.blur(); }
    });
    document.addEventListener('click', (e) => { if (!e.target.closest('.topbar-search')) box.classList.add('hidden'); });
    document.addEventListener('keydown', (e) => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); input.focus(); } });
  }

  // ---------- kanban drag & drop ----------
  function initKanban() {
    $$('[data-kanban]').forEach(board => {
      const endpoint = board.dataset.kanban;
      let dragged = null;
      board.addEventListener('dragstart', e => { const c = e.target.closest('.kcard'); if (!c) return; dragged = c; c.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', c.dataset.id); });
      board.addEventListener('dragend', () => { if (dragged) dragged.classList.remove('dragging'); $$('.drag-over', board).forEach(l => l.classList.remove('drag-over')); });
      $$('.kanban-list', board).forEach(list => {
        list.addEventListener('dragover', e => {
          e.preventDefault(); list.classList.add('drag-over');
          const after = [...list.querySelectorAll('.kcard:not(.dragging)')].find(c => e.clientY < c.getBoundingClientRect().top + c.offsetHeight / 2);
          if (dragged) { after ? list.insertBefore(dragged, after) : list.appendChild(dragged); }
        });
        list.addEventListener('dragleave', e => { if (!list.contains(e.relatedTarget)) list.classList.remove('drag-over'); });
        list.addEventListener('drop', async e => {
          e.preventDefault(); list.classList.remove('drag-over');
          if (!dragged) return;
          const ids = [...list.querySelectorAll('.kcard')].map(c => c.dataset.id);
          const prevStage = dragged.dataset.stage;
          try {
            const res = await api(endpoint, { method: 'POST', body: { id: dragged.dataset.id, stage_id: list.dataset.stage, order: ids } });
            dragged.dataset.stage = list.dataset.stage;
            if (res && res.columns) updateColumnTotals(board, res.columns);
            if (prevStage !== list.dataset.stage) toast(res && res.message ? res.message : 'Moved', 'success');
          } catch (err) { toast(err.message, 'error'); setTimeout(() => location.reload(), 900); }
        });
      });
    });
  }
  function updateColumnTotals(board, columns) {
    Object.entries(columns).forEach(([stage, info]) => {
      const col = board.querySelector('[data-col="' + stage + '"]'); if (!col) return;
      const c = col.querySelector('.col-count'); if (c) c.textContent = info.count;
      const s = col.querySelector('.col-sum'); if (s) s.textContent = info.sum;
    });
  }

  // ---------- bulk selection ----------
  function initBulk() {
    $$('[data-bulk]').forEach(wrap => {
      const bar = $('.bulk-bar', wrap);
      const all = $('input[data-check-all]', wrap);
      const boxes = () => $$('input[data-check]', wrap);
      const sync = () => {
        const sel = boxes().filter(b => b.checked);
        if (bar) { bar.classList.toggle('show', sel.length > 0); const c = $('.bulk-count', bar); if (c) c.textContent = sel.length; }
        $$('input[name="ids[]"][type=hidden]', bar || wrap).forEach(i => i.remove());
        if (bar) { const form = $('form', bar); if (form) sel.forEach(b => { const h = document.createElement('input'); h.type = 'hidden'; h.name = 'ids[]'; h.value = b.value; form.appendChild(h); }); }
      };
      if (all) all.addEventListener('change', () => { boxes().forEach(b => b.checked = all.checked); sync(); });
      wrap.addEventListener('change', e => { if (e.target.matches('input[data-check]')) sync(); });
    });
  }

  // ---------- delegated events ----------
  document.addEventListener('click', (e) => {
    const t = e.target;
    const dd = t.closest('[data-dropdown]');
    if (dd) {
      e.preventDefault();
      const wrap = dd.closest('.dropdown');
      const wasOpen = wrap.classList.contains('open');
      $$('.dropdown.open').forEach(d => d.classList.remove('open'));
      if (!wasOpen) { wrap.classList.add('open'); if (wrap.id === 'notif-dropdown') loadNotifications(); }
      return;
    }
    if (!t.closest('.dropdown-menu')) $$('.dropdown.open').forEach(d => d.classList.remove('open'));

    const mo = t.closest('[data-modal-open]');
    if (mo) { e.preventDefault(); openModal(mo.dataset.modalOpen); return; }
    if (t.closest('[data-modal-close]') || t.classList.contains('modal-backdrop')) { if (t.id !== 'confirm-modal') closeModal(t.closest('.modal-backdrop') || t); return; }

    const th = t.closest('[data-theme-set]');
    if (th) { e.preventDefault(); applyTheme(th.dataset.themeSet); api(BASE + '/preferences/theme', { method: 'POST', body: { theme: th.dataset.themeSet } }).catch(() => {}); return; }
    if (t.closest('[data-theme-toggle]')) { e.preventDefault(); const next = currentTheme() === 'dark' ? 'light' : 'dark'; applyTheme(next); api(BASE + '/preferences/theme', { method: 'POST', body: { theme: next } }).catch(() => {}); return; }

    if (t.closest('.menu-toggle')) { document.body.classList.toggle('nav-open'); return; }
    if (document.body.classList.contains('nav-open') && !t.closest('.sidebar')) document.body.classList.remove('nav-open');

    const tab = t.closest('[data-tab]');
    if (tab) {
      e.preventDefault();
      const group = tab.closest('.tabs');
      $$('[data-tab]', group).forEach(x => x.classList.toggle('active', x === tab));
      const scope = group.parentElement;
      $$(':scope > .tab-panel', scope).forEach(p => p.classList.toggle('active', p.id === tab.dataset.tab));
      try { history.replaceState(null, '', '#' + tab.dataset.tab); } catch (err) {}
      renderCharts(document.getElementById(tab.dataset.tab));
      return;
    }

    const cp = t.closest('[data-copy]');
    if (cp) {
      e.preventDefault();
      const src = document.getElementById(cp.dataset.copy);
      const text = src ? (src.value || src.textContent) : cp.dataset.copy;
      navigator.clipboard.writeText(text).then(() => toast('Copied to clipboard', 'success'), () => { if (src && src.select) { src.select(); } });
      return;
    }

    const ajax = t.closest('[data-ajax-post]');
    if (ajax) {
      e.preventDefault();
      const go = () => {
        ajax.classList.add('disabled');
        api(ajax.dataset.ajaxPost, { method: 'POST', body: {} })
          .then(r => { toast((r && r.message) || 'Done', 'success'); if (ajax.dataset.reload !== undefined) setTimeout(() => location.reload(), 600); })
          .catch(err => toast(err.message, 'error'))
          .finally(() => ajax.classList.remove('disabled'));
      };
      ajax.dataset.confirm ? confirmDialog(ajax.dataset.confirm, go, false) : go();
      return;
    }
  });

  // Forms with data-confirm → custom confirmation dialog
  document.addEventListener('submit', (e) => {
    const f = e.target;
    if (f.dataset.confirm && !f._confirmed) {
      e.preventDefault();
      confirmDialog(f.dataset.confirm, () => { f._confirmed = true; f.requestSubmit ? f.requestSubmit() : f.submit(); }, f.dataset.confirmStyle !== 'primary');
      return;
    }
    const btn = f.querySelector('button[type=submit]:not([data-keep])');
    if (btn && !f.dataset.noLock) { setTimeout(() => { btn.disabled = true; }, 0); setTimeout(() => { btn.disabled = false; }, 8000); }
  });

  document.addEventListener('change', (e) => {
    if (e.target.matches('[data-autosubmit]')) e.target.form.requestSubmit ? e.target.form.requestSubmit() : e.target.form.submit();
  });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') $$('.modal-backdrop.open').forEach(m => m.id !== 'confirm-modal' ? m.classList.remove('open') : m.classList.remove('open')); });

  // ---------- init ----------
  document.addEventListener('DOMContentLoaded', () => {
    if (window.lucide) window.lucide.createIcons();
    renderCharts();
    initSearch();
    initKanban();
    initBulk();
    if ($('#notif-menu')) { loadNotifications(); setInterval(loadNotifications, 60000); }
    if ($('#inbox-btn')) { loadInboxUnread(); setInterval(loadInboxUnread, 60000); }
    if (location.hash) { const tab = $('[data-tab="' + location.hash.slice(1) + '"]'); if (tab) tab.click(); }
    $$('.alert[data-autohide]').forEach(a => setTimeout(() => { a.style.transition = 'opacity .4s'; a.style.opacity = '0'; setTimeout(() => a.remove(), 400); }, 5000));
  });
  document.addEventListener('themechange', () => renderCharts());

  window.CRM = { api, toast, openModal, closeModal, confirmDialog, renderCharts, applyTheme, BASE, refreshIcons: () => window.lucide && window.lucide.createIcons() };
})();
