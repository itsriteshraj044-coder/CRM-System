/* Documents & E-Signature: placeholder chips in the editors and the signature pad on the public signing page.
   Vanilla JS, no dependencies (the public page does not load app.js). */
(function () {
  'use strict';

  // ---------- insert {{placeholder}} at the cursor ----------
  document.addEventListener('click', function (e) {
    var chip = e.target.closest ? e.target.closest('[data-insert]') : null;
    if (!chip) return;
    var ta = document.getElementById(chip.getAttribute('data-target'));
    if (!ta) return;
    var text = chip.getAttribute('data-insert');
    var start = typeof ta.selectionStart === 'number' ? ta.selectionStart : ta.value.length;
    var end = typeof ta.selectionEnd === 'number' ? ta.selectionEnd : start;
    ta.value = ta.value.slice(0, start) + text + ta.value.slice(end);
    ta.focus();
    var pos = start + text.length;
    try { ta.setSelectionRange(pos, pos); } catch (err) {}
  });

  // ---------- signature pad ----------
  var form = document.querySelector('[data-sign-form]');
  if (!form) return;
  var canvas = form.querySelector('[data-sig-pad]');
  var modeInput = form.querySelector('[data-sign-mode]');
  var sigInput = form.querySelector('[data-signature]');
  var nameInput = form.querySelector('[data-signer-name]');
  var typedPreview = form.querySelector('[data-typed-preview]');
  var hint = form.querySelector('[data-sig-hint]');
  var errorEl = form.querySelector('[data-sig-error]');
  var modes = form.querySelector('[data-sig-modes]');
  if (!canvas || !canvas.getContext) return; // no canvas support: keep the typed signature

  var ctx = canvas.getContext('2d');
  var drawing = false, dirty = false, last = null, mode = 'draw';
  var MAX_DATA_URL = 380000; // ~280 KB of PNG; the server accepts 300 KB

  function setupCanvas() {
    var rect = canvas.getBoundingClientRect();
    if (!rect.width) return;
    var ratio = Math.max(window.devicePixelRatio || 1, 1);
    var snapshot = dirty ? canvas.toDataURL('image/png') : null;
    canvas.width = Math.round(rect.width * ratio);
    canvas.height = Math.round(rect.height * ratio);
    ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
    ctx.lineWidth = 2.4;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#111111';
    if (snapshot) {
      var img = new Image();
      img.onload = function () { ctx.drawImage(img, 0, 0, rect.width, rect.height); };
      img.src = snapshot;
    }
  }

  function point(e) {
    var rect = canvas.getBoundingClientRect();
    var src = e.touches && e.touches[0] ? e.touches[0] : (e.changedTouches && e.changedTouches[0] ? e.changedTouches[0] : e);
    return { x: src.clientX - rect.left, y: src.clientY - rect.top };
  }

  function start(e) {
    if (e.button !== undefined && e.button !== 0 && e.pointerType === 'mouse') return;
    e.preventDefault();
    drawing = true;
    last = point(e);
    ctx.beginPath();
    ctx.arc(last.x, last.y, ctx.lineWidth / 2, 0, Math.PI * 2);
    ctx.fillStyle = '#111111';
    ctx.fill();
    markDirty();
  }

  function move(e) {
    if (!drawing) return;
    e.preventDefault();
    var p = point(e);
    ctx.beginPath();
    ctx.moveTo(last.x, last.y);
    var mx = (last.x + p.x) / 2, my = (last.y + p.y) / 2;
    ctx.quadraticCurveTo(last.x, last.y, mx, my);
    ctx.lineTo(p.x, p.y);
    ctx.stroke();
    last = p;
  }

  function end() { drawing = false; last = null; }

  function markDirty() {
    dirty = true;
    if (hint) hint.hidden = true;
    if (errorEl) errorEl.hidden = true;
  }

  function clearPad() {
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.restore();
    dirty = false;
    if (hint) hint.hidden = false;
  }

  if (window.PointerEvent) {
    canvas.addEventListener('pointerdown', function (e) { try { canvas.setPointerCapture(e.pointerId); } catch (err) {} start(e); });
    canvas.addEventListener('pointermove', move);
    canvas.addEventListener('pointerup', end);
    canvas.addEventListener('pointercancel', end);
    canvas.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') end(); });
  } else {
    canvas.addEventListener('mousedown', start);
    window.addEventListener('mousemove', move);
    window.addEventListener('mouseup', end);
    canvas.addEventListener('touchstart', start, { passive: false });
    canvas.addEventListener('touchmove', move, { passive: false });
    canvas.addEventListener('touchend', end);
    canvas.addEventListener('touchcancel', end);
  }

  var clearBtn = form.querySelector('[data-sig-clear]');
  if (clearBtn) clearBtn.addEventListener('click', clearPad);

  function setMode(m) {
    mode = m;
    modeInput.value = m;
    form.querySelectorAll('[data-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== m; });
    if (modes) modes.querySelectorAll('[data-mode]').forEach(function (b) {
      var on = b.getAttribute('data-mode') === m;
      b.classList.toggle('active', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    if (errorEl) errorEl.hidden = true;
    if (m === 'draw') setupCanvas();
  }

  if (modes) {
    modes.hidden = false;
    modes.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mode]');
      if (b) setMode(b.getAttribute('data-mode'));
    });
  }
  if (nameInput && typedPreview) {
    nameInput.addEventListener('input', function () { typedPreview.textContent = nameInput.value; });
  }

  var resizeTimer = null;
  window.addEventListener('resize', function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () { if (mode === 'draw') setupCanvas(); }, 150);
  });

  /** Export the strokes as a compact PNG (max 700px wide, transparent background). */
  function exportPng() {
    var rect = canvas.getBoundingClientRect();
    var w = Math.min(700, Math.round(rect.width)) || 700;
    var h = Math.round(w * (canvas.height / canvas.width)) || 180;
    var out = document.createElement('canvas');
    out.width = w;
    out.height = h;
    out.getContext('2d').drawImage(canvas, 0, 0, w, h);
    return out.toDataURL('image/png');
  }

  form.addEventListener('submit', function (e) {
    if (mode === 'draw') {
      if (!dirty) {
        e.preventDefault();
        if (errorEl) { errorEl.textContent = 'Please draw your signature in the box, or switch to "Type".'; errorEl.hidden = false; }
        return;
      }
      var data = exportPng();
      if (data.length > MAX_DATA_URL) {
        e.preventDefault();
        if (errorEl) { errorEl.textContent = 'The signature is too detailed. Please clear it and sign again.'; errorEl.hidden = false; }
        return;
      }
      sigInput.value = data;
    } else {
      sigInput.value = '';
    }
    var btn = form.querySelector('button[type=submit]');
    if (btn) setTimeout(function () { btn.disabled = true; }, 0);
  });

  setMode('draw');
})();
