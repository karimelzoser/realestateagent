/* ASK CRM v3 - admin interactions. Vanilla JS, no dependencies. */
(function () {
  'use strict';
  var boot = {};
  try { boot = JSON.parse(document.getElementById('ask-boot').textContent || '{}'); } catch (e) { boot = {}; }
  var API = 'api.php';

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function el(tag, cls, html) { var n = document.createElement(tag); if (cls) n.className = cls; if (html !== undefined) n.innerHTML = html; return n; }

  /* ---------- sidebar + theme ---------- */
  var sidebar = document.getElementById('sidebar');
  var scrim = $('.nav-scrim');
  function nav(open) {
    if (!sidebar) return;
    sidebar.classList.toggle('open', open);
    if (scrim) scrim.classList.toggle('show', open);
  }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-nav-open]')) { nav(true); return; }
    if (e.target.closest('[data-nav-close]')) { nav(false); return; }
    var t = e.target.closest('[data-theme-toggle]');
    if (t) {
      var next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      try { localStorage.setItem('ask-theme', next); } catch (err) {}
      return;
    }
    var c = e.target.closest('[data-copy]');
    if (c) {
      var v = c.getAttribute('data-copy');
      (navigator.clipboard ? navigator.clipboard.writeText(v) : Promise.reject()).then(function () {
        var old = c.innerHTML; c.innerHTML = '✓';
        setTimeout(function () { c.innerHTML = old; }, 1200);
      }).catch(function () {});
      return;
    }
    var d = e.target.closest('[data-confirm]');
    if (d && !window.confirm(d.getAttribute('data-confirm'))) { e.preventDefault(); e.stopPropagation(); }
  });
  try {
    var saved = localStorage.getItem('ask-theme');
    if (saved === 'dark' || saved === 'light') document.documentElement.setAttribute('data-theme', saved);
  } catch (err) {}

  document.addEventListener('change', function (e) {
    if (e.target.matches('[data-autosubmit]')) {
      var f = e.target.form; if (f) f.submit();
    }
    if (e.target.matches('[data-file-label]')) {
      var lab = document.getElementById(e.target.getAttribute('data-file-label'));
      if (lab) lab.textContent = e.target.files.length ? Array.prototype.map.call(e.target.files, function (f) { return f.name; }).join(', ') : lab.getAttribute('data-empty') || '';
    }
  });

  function toast(msg, kind) {
    var t = el('div', 'toast ' + (kind === 'err' ? 'toast-err' : 'toast-info'), '<div></div>');
    t.firstChild.textContent = msg;
    var host = $('.content') || document.body;
    host.insertBefore(t, host.firstChild);
    setTimeout(function () { t.remove(); }, 4200);
  }

  function post(body) {
    body.csrf = boot.csrf || '';
    return fetch(API, {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'fetch' },
      body: JSON.stringify(body), credentials: 'same-origin'
    }).then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); });
  }

  /* ---------- inbox ---------- */
  var inbox = document.getElementById('inbox');
  if (inbox) {
    var convId = parseInt(inbox.getAttribute('data-conv') || '0', 10);
    var thread = document.getElementById('thread');
    var lastId = thread ? parseInt(thread.getAttribute('data-last') || '0', 10) : 0;
    var form = document.getElementById('composer-form');
    var box = document.getElementById('composer-text');
    var list = document.getElementById('conv-list');
    var polling = true, busy = false;

    function atBottom() { return thread ? (thread.scrollHeight - thread.scrollTop - thread.clientHeight) < 120 : true; }
    function toBottom() { if (thread) thread.scrollTop = thread.scrollHeight; }
    if (thread) toBottom();

    $$('.conv').forEach(function (c) {
      c.addEventListener('click', function () {
        window.location.href = c.getAttribute('data-href');
      });
    });
    var back = $('[data-mobile-back]');
    if (back) back.addEventListener('click', function () { inbox.classList.remove('view-thread'); });

    if (box) {
      box.addEventListener('input', function () {
        box.style.height = 'auto';
        box.style.height = Math.min(160, box.scrollHeight) + 'px';
      });
      box.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.metaKey) { e.preventDefault(); if (form) form.requestSubmit(); }
      });
    }
    var tpl = document.getElementById('tpl-pick');
    if (tpl) tpl.addEventListener('change', function () {
      if (!tpl.value) return;
      var opt = tpl.options[tpl.selectedIndex];
      var body = opt.getAttribute('data-body') || '';
      if (box) { box.value = body.replace(/\{\{\d+\}\}/g, ''); box.focus(); box.dispatchEvent(new Event('input')); }
      tpl.value = '';
    });
    $$('[data-quick]').forEach(function (q) {
      q.addEventListener('click', function () {
        if (!box) return;
        box.value = q.getAttribute('data-quick');
        box.focus(); box.dispatchEvent(new Event('input'));
      });
    });

    if (form) form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (busy || !box || !box.value.trim()) return;
      var text = box.value.trim();
      busy = true;
      var btn = form.querySelector('button[type=submit]');
      if (btn) btn.disabled = true;
      post({ action: 'send', conv: convId, text: text }).then(function (j) {
        busy = false;
        if (btn) btn.disabled = false;
        if (!j.ok) { toast(j.error || 'Send failed', 'err'); return; }
        box.value = ''; box.style.height = 'auto';
        if (j.message_html) { thread.insertAdjacentHTML('beforeend', j.message_html); lastId = j.last_id || lastId; toBottom(); }
        if (j.notice) toast(j.notice);
      }).catch(function () { busy = false; if (btn) btn.disabled = false; toast('Network error', 'err'); });
    });

    $$('[data-mode]').forEach(function (b) {
      b.addEventListener('click', function () {
        var mode = b.getAttribute('data-mode');
        post({ action: 'mode', conv: convId, mode: mode }).then(function (j) {
          if (!j.ok) { toast(j.error || 'Failed', 'err'); return; }
          window.location.reload();
        });
      });
    });

    function applyStatuses(updates) {
      (updates || []).forEach(function (u) {
        var b = thread && thread.querySelector('[data-id="' + u.id + '"] .meta');
        if (b && u.html) b.innerHTML = u.html;
      });
    }

    function poll() {
      if (!polling || !convId || document.hidden) return;
      fetch(API + '?action=poll&conv=' + convId + '&after=' + lastId, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) return;
          if (j.messages && j.messages.length) {
            var stick = atBottom();
            j.messages.forEach(function (m) { thread.insertAdjacentHTML('beforeend', m); });
            lastId = j.last_id || lastId;
            thread.setAttribute('data-last', lastId);
            if (stick) toBottom();
          }
          applyStatuses(j.statuses);
          if (j.typing) {
            var ind = document.getElementById('typing');
            if (ind) ind.classList.toggle('hidden', !j.typing);
          }
          if (j.window_open !== undefined) {
            var wn = document.getElementById('window-note');
            if (wn) wn.classList.toggle('hidden', !!j.window_open);
            var sb = document.getElementById('send-btn');
            if (sb) sb.disabled = !j.window_open && !j.can_template;
          }
          if (j.unread_total !== undefined) {
            var nb = document.querySelector('.nav-badge');
            if (nb) { nb.textContent = j.unread_total; nb.style.display = j.unread_total > 0 ? '' : 'none'; }
          }
        }).catch(function () {});
    }
    setInterval(poll, 5000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
    window.addEventListener('beforeunload', function () { polling = false; });

    $$('[data-assign]').forEach(function (s) {
      s.addEventListener('change', function () {
        post({ action: 'assign', conv: convId, admin: s.value }).then(function (j) { if (j.ok) toast('Saved'); });
      });
    });
    var noteForm = document.getElementById('note-form');
    if (noteForm) noteForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var ta = noteForm.querySelector('textarea');
      post({ action: 'note', lead: noteForm.getAttribute('data-lead'), text: ta.value }).then(function (j) {
        if (j.ok) { ta.value = ''; toast('Note added'); setTimeout(function () { window.location.reload(); }, 400); }
      });
    });
    var factForm = document.getElementById('fact-form');
    if (factForm) factForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var k = factForm.querySelector('[name=k]').value, v = factForm.querySelector('[name=v]').value;
      post({ action: 'fact', lead: factForm.getAttribute('data-lead'), k: k, v: v }).then(function (j) {
        if (j.ok) window.location.reload(); else toast(j.error || 'Failed', 'err');
      });
    });
  }

  /* ---------- kanban ---------- */
  var board = document.getElementById('board');
  if (board) {
    var dragged = null;
    $$('.lead-card', board).forEach(function (card) {
      card.setAttribute('draggable', 'true');
      card.addEventListener('dragstart', function (e) {
        dragged = card; card.classList.add('dragging');
        try { e.dataTransfer.setData('text/plain', card.getAttribute('data-lead')); } catch (err) {}
        e.dataTransfer.effectAllowed = 'move';
      });
      card.addEventListener('dragend', function () { card.classList.remove('dragging'); dragged = null; });
    });
    $$('.kan-col', board).forEach(function (col) {
      col.addEventListener('dragover', function (e) { e.preventDefault(); col.classList.add('drag-over'); });
      col.addEventListener('dragleave', function () { col.classList.remove('drag-over'); });
      col.addEventListener('drop', function (e) {
        e.preventDefault(); col.classList.remove('drag-over');
        if (!dragged) return;
        var lead = dragged.getAttribute('data-lead');
        var stage = col.getAttribute('data-stage');
        var target = col.querySelector('.kan-body');
        if (target) target.appendChild(dragged);
        post({ action: 'stage', lead: lead, stage: stage }).then(function (j) {
          if (!j.ok) { toast(j.error || 'Move failed', 'err'); return; }
          toast(boot.lang === 'ar' ? 'تم نقل العميل' : 'Lead moved');
          updateCounts();
        });
      });
    });
    function updateCounts() {
      $$('.kan-col', board).forEach(function (col) {
        var n = col.querySelectorAll('.lead-card').length;
        var c = col.querySelector('.count');
        if (c) c.textContent = n;
      });
    }
  }

  /* ---------- live search filter on lists ---------- */
  var filter = document.getElementById('list-filter');
  if (filter && list) {
    filter.addEventListener('input', function () {
      var q = filter.value.toLowerCase();
      $$('.conv', list).forEach(function (c) {
        var hay = (c.getAttribute('data-search') || '').toLowerCase();
        c.style.display = hay.indexOf(q) === -1 ? 'none' : '';
      });
    });
  }

  /* ---------- dropzone ---------- */
  var drop = document.getElementById('drop');
  if (drop) {
    var input = document.getElementById('file');
    ['dragenter', 'dragover'].forEach(function (e) { drop.addEventListener(e, function (ev) { ev.preventDefault(); drop.classList.add('hot'); }); });
    ['dragleave', 'drop'].forEach(function (e) { drop.addEventListener(e, function (ev) { ev.preventDefault(); drop.classList.remove('hot'); }); });
    drop.addEventListener('drop', function (ev) {
      if (input && ev.dataTransfer.files.length) { input.files = ev.dataTransfer.files; input.dispatchEvent(new Event('change', { bubbles: true })); }
    });
    drop.addEventListener('click', function (ev) { if (input && ev.target.tagName !== 'LABEL') input.click(); });
  }

  /* ---------- polling for the dashboard (soft refresh) ---------- */
  var live = document.querySelector('[data-live]');
  if (live) {
    setInterval(function () {
      if (document.hidden) return;
      fetch(API + '?action=summary', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
        if (!j.ok) return;
        Object.keys(j.values || {}).forEach(function (k) {
          var n = document.querySelector('[data-kpi="' + k + '"]');
          if (n && n.textContent !== String(j.values[k])) n.textContent = j.values[k];
        });
      }).catch(function () {});
    }, 30000);
  }
})();
