(function () {
  var boot = JSON.parse(document.getElementById('e-boot').textContent);
  var go = document.getElementById('e-go'), st = document.getElementById('e-status');
  async function post(action, body) {
    body.csrf = boot.csrf;
    var r = await fetch('api.php?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) });
    return r.json();
  }
  go.addEventListener('click', async function () {
    go.disabled = true; st.textContent = 'Starting...';
    var s = await post('eval_start', { model: document.getElementById('e-model').value, judge: document.getElementById('e-judge').value });
    if (!s.ok) { st.textContent = s.error || 'Failed'; go.disabled = false; return; }
    var pass = 0, fail = 0;
    for (var i = 0; i < s.ids.length; i++) {
      st.textContent = 'Question ' + (i + 1) + ' of ' + s.ids.length + ' (pass ' + pass + ', fail ' + fail + ')';
      try { var j = await post('eval_item', { run: s.run, id: s.ids[i] }); if (j.ok && j.pass) pass++; else fail++; } catch (e) { fail++; }
    }
    st.textContent = 'Done. Reloading...'; location.href = 'ai.php?tab=eval&run=' + s.run;
  });
})();
