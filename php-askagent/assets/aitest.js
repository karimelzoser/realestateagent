(function () {
  var boot = JSON.parse(document.getElementById('t-boot').textContent);
  var log = document.getElementById('t-log'), input = document.getElementById('t-text'), btn = document.getElementById('t-send');
  var hist = [];
  function el(tag, css, text) { var e = document.createElement(tag); if (css) e.style.cssText = css; if (text != null) e.textContent = text; return e; }
  function bubble(text, mine) {
    return el('div', 'max-width:80%;padding:7px 11px;border-radius:12px;white-space:pre-wrap;align-self:' + (mine ? 'flex-end;background:#dcf8c6;color:#111' : 'flex-start;background:#f1f1f1;color:#111'), text);
  }
  function note(lines) {
    var d = el('details', 'font-size:12px;color:#555;align-self:flex-start;max-width:95%');
    d.appendChild(el('summary', 'cursor:pointer', lines.head));
    var pre = el('pre', 'white-space:pre-wrap;margin:6px 0;font-size:12px;direction:ltr;text-align:left', lines.body);
    d.appendChild(pre); return d;
  }
  async function send() {
    var text = input.value.trim(); if (!text) return;
    input.value = ''; btn.disabled = true;
    log.appendChild(bubble(text, true)); log.scrollTop = log.scrollHeight;
    var wait = el('div', 'color:#888;font-size:12px', '...'); log.appendChild(wait);
    try {
      var r = await fetch('api.php?action=ai_test', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin',
        body: JSON.stringify({ csrf: boot.csrf, text: text, history: hist, name: document.getElementById('t-name').value, model: document.getElementById('t-model').value }) });
      var j = await r.json(); wait.remove();
      if (!j.ok) { log.appendChild(el('div', 'color:#b91c1c;font-size:13px', j.error || 'Failed')); }
      else {
        hist.push({ role: 'user', content: text });
        j.bubbles.forEach(function (b, i) { log.appendChild(bubble(b, false)); if (j.delays[i] != null && j.delays[i] > 0) log.appendChild(el('div', 'font-size:11px;color:#888;align-self:flex-start', 'real chat would wait ~' + j.delays[i] + 's before this bubble')); });
        hist.push({ role: 'assistant', content: j.bubbles.join('\n') });
        var body = [];
        j.calls.forEach(function (c) { body.push('TOOL ' + c.tool + (c.mode !== 'on' ? ' [' + c.mode + ']' : '') + '\n  args: ' + JSON.stringify(c.args) + '\n  result: ' + c.result); });
        if (j.would.length) body.push('WOULD DO (not done in test): ' + j.would.map(function (w) { return w[0] + ' ' + JSON.stringify(w[1]); }).join('; '));
        if (j.facts && Object.keys(j.facts).length) body.push('FACTS it wants to save: ' + JSON.stringify(j.facts));
        if (j.stage) body.push('STAGE: ' + j.stage);
        if (j.handoff) body.push('HANDOFF: ' + JSON.stringify(j.handoff));
        if (j.opt_out) body.push('OPT-OUT requested');
        if (j.reply_mode === 'ask') body.push('NOTE: replies are set to "Ask first", so in real chats this would wait for your approval.');
        var tools = j.calls.map(function (c) { return c.tool; });
        log.appendChild(note({ head: 'intent: ' + j.intent + ' | tools: ' + (tools.join(', ') || 'none') + ' | ' + j.model + ' | ' + j.latency_ms + ' ms | ' + (j.tokens_in + j.tokens_out) + ' tokens', body: body.join('\n\n') || 'No tools used.' }));
      }
    } catch (e) { wait.remove(); log.appendChild(el('div', 'color:#b91c1c;font-size:13px', 'Network error')); }
    btn.disabled = false; log.scrollTop = log.scrollHeight; input.focus();
  }
  btn.addEventListener('click', send);
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(); } });
  document.getElementById('t-reset').addEventListener('click', function () { hist = []; log.textContent = ''; });
})();
