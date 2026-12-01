/**
 * ASK lead intake from Google Sheets.
 * 1. In the sheet: Extensions > Apps Script. Paste this file.
 * 2. Project Settings > Script properties: add ASK_URL (your intake URL from Settings > Lead intake) and ASK_TOKEN (your API token).
 * 3. Row 1 must have these headers (any order): phone, name, email, project, message, campaign, consent_source
 * 4. Triggers > Add trigger > sendNewRows > From spreadsheet > On change (or On form submit).
 * Rows already sent are marked in a column called "ask_status". A row without consent_source is saved but never contacted first.
 * Not tested against a live Google account by the developer: run "sendNewRows" once by hand and check the ask_status column.
 */
function sendNewRows() {
  var props = PropertiesService.getScriptProperties();
  var url = props.getProperty('ASK_URL'), token = props.getProperty('ASK_TOKEN');
  if (!url || !token) throw new Error('Set ASK_URL and ASK_TOKEN in Script properties');
  var sheet = SpreadsheetApp.getActiveSheet();
  var data = sheet.getDataRange().getValues();
  if (data.length < 2) return;
  var head = data[0].map(function (h) { return String(h).trim().toLowerCase(); });
  var statusCol = head.indexOf('ask_status');
  if (statusCol < 0) { statusCol = head.length; sheet.getRange(1, statusCol + 1).setValue('ask_status'); }
  for (var i = 1; i < data.length; i++) {
    if (String(data[i][statusCol] || '') !== '') continue;
    var body = {};
    ['phone', 'name', 'email', 'project', 'message', 'campaign', 'consent_source'].forEach(function (k) {
      var c = head.indexOf(k); if (c >= 0 && data[i][c] !== '') body[k] = String(data[i][c]);
    });
    if (!body.phone) { sheet.getRange(i + 1, statusCol + 1).setValue('skipped: no phone'); continue; }
    body.source = 'google-sheet';
    var res = UrlFetchApp.fetch(url, { method: 'post', contentType: 'application/json', headers: { Authorization: 'Bearer ' + token }, payload: JSON.stringify(body), muteHttpExceptions: true });
    var code = res.getResponseCode(), txt = res.getContentText();
    var note = code === 200 ? 'sent to ASK' : 'error ' + code;
    try { var j = JSON.parse(txt); if (code === 200 && j.first_contact) note += ' (first contact: ' + j.first_contact + ')'; } catch (e) {}
    sheet.getRange(i + 1, statusCol + 1).setValue(note);
  }
}
