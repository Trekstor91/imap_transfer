(() => {
  const root = document.getElementById('job');
  const id = parseInt(root.dataset.id, 10);
  const $ = s => document.getElementById(s);
  const statusLabel = { pending: 'Wartet', running: 'Läuft', done: 'Fertig', failed: 'Fehlgeschlagen', cancelled: 'Abgebrochen' };
  const folderLabel = { pending: 'Wartet', running: 'In Arbeit', done: 'Fertig' };
  let liveLoop = false;
  let pollTimer = null;
  let last = null;

  function active(p) { return p.status === 'pending' || p.status === 'running'; }

  function render(p) {
    if (p.error && !p.status) { $('j-message').textContent = p.error; return; }
    last = p;
    const st = $('j-status');
    st.textContent = statusLabel[p.status] || p.status;
    st.className = 'status s-' + p.status;
    $('j-mode').textContent = active(p) ? (p.mode === 'live' ? 'Live-Ausführung' + (liveLoop ? '' : ' (pausiert)') : 'Hintergrund (Cronjob)') : '';
    $('j-bar').style.width = p.percent + '%';
    $('j-pct').textContent = p.percent.toLocaleString('de-DE') + ' %';
    $('j-stats').innerHTML =
      '<b>' + p.processed.toLocaleString('de-DE') + '</b> von <b>' + p.total.toLocaleString('de-DE') + '</b> Nachrichten · ' +
      p.done.toLocaleString('de-DE') + ' kopiert (' + esc(p.bytes) + ') · ' +
      p.skipped.toLocaleString('de-DE') + ' übersprungen · ' +
      '<span class="' + (p.errors ? 'err' : '') + '">' + p.errors.toLocaleString('de-DE') + ' Fehler</span>' +
      ' · Laufzeit ' + esc(p.elapsed) + (p.eta ? ' · Rest ca. ' + esc(p.eta) : '');
    $('j-current').textContent = p.current ? 'Aktuell: ' + p.current : '';
    $('j-message').textContent = (!active(p) || p.message) ? (p.message || '') : '';
    $('j-message').className = p.status === 'failed' ? 'err' : '';

    $('j-folders').innerHTML = p.folders.map(f =>
      '<tr><td>' + esc(f.name) + '</td><td>' + (folderLabel[f.status] || f.status) + '</td>' +
      '<td class="num">' + f.total + '</td><td class="num">' + f.done + '</td><td class="num">' + f.skipped + '</td>' +
      '<td class="num' + (f.errors ? ' err' : '') + '">' + f.errors + '</td></tr>').join('');

    const log = $('j-log');
    log.innerHTML = p.log.map(l => '<div class="l-' + esc(l.level) + '"><span class="muted">' + esc(l.time) + '</span> ' + esc(l.msg) + '</div>').join('');
    log.scrollTop = log.scrollHeight;

    const isActive = active(p);
    $('b-cancel').classList.toggle('hidden', !isActive);
    $('b-bg').classList.toggle('hidden', !isActive || p.mode !== 'live');
    $('b-live').classList.toggle('hidden', !isActive || liveLoop);
    $('j-bginfo').classList.toggle('hidden', !isActive || p.mode !== 'background');
    document.title = (isActive ? p.percent + ' % – ' : '') + 'Job #' + id;
  }

  async function runLive() {
    if (liveLoop) return;
    liveLoop = true;
    stopPoll();
    if (last && last.mode !== 'live') await api('mode', { id, mode: 'live' });
    let errors = 0;
    while (liveLoop) {
      const p = await api('step', { id }).catch(() => null);
      if (!p || (p.error && !p.status)) {
        if (++errors >= 5) { liveLoop = false; break; }
        await sleep(3000);
        continue;
      }
      errors = 0;
      render(p);
      if (!active(p) || p.mode !== 'live') { liveLoop = false; break; }
      if (p.busy) await sleep(2000);
    }
    liveLoop = false;
    if (last) render(last);
    startPoll();
  }

  function sleep(ms) { return new Promise(r => setTimeout(r, ms)); }

  async function poll() {
    const p = await api('status', { id }).catch(() => null);
    if (p) render(p);
    if (p && !active(p)) stopPoll();
  }
  function startPoll() { stopPoll(); pollTimer = setInterval(poll, 5000); }
  function stopPoll() { if (pollTimer) clearInterval(pollTimer); pollTimer = null; }

  $('b-live').addEventListener('click', runLive);
  $('b-bg').addEventListener('click', async () => {
    liveLoop = false;
    await api('mode', { id, mode: 'background' });
    await poll();
    startPoll();
  });
  $('b-cancel').addEventListener('click', async () => {
    if (!confirm('Transfer wirklich abbrechen? Bereits kopierte Nachrichten bleiben im Ziel erhalten.')) return;
    liveLoop = false;
    await api('cancel', { id });
    poll();
  });

  window.addEventListener('beforeunload', e => {
    if (liveLoop) { e.preventDefault(); e.returnValue = ''; }
  });

  (async () => {
    await poll();
    if (last && active(last) && last.mode === 'live' && root.dataset.live === '1') {
      runLive();
    } else if (last && active(last)) {
      startPoll();
    }
  })();
})();
