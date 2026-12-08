// Gemeinsame Hilfsfunktionen
const CSRF = document.querySelector('meta[name=csrf]').content;

async function api(action, data = {}) {
  const res = await fetch('index.php?r=api/' + action, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify(data),
    credentials: 'same-origin',
  });
  let json;
  try { json = await res.json(); } catch (e) { json = { ok: false, error: 'Ungültige Serverantwort (HTTP ' + res.status + ')' }; }
  if (res.status === 401) { location.href = 'index.php?r=login'; }
  return json;
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function setResult(el, ok, msg) {
  el.className = (el.className.replace(/\b(ok|err|busy)\b/g, '').trim() + ' ' + (ok === null ? 'busy' : ok ? 'ok' : 'err')).trim();
  el.textContent = msg;
}
