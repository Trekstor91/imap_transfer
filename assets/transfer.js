(() => {
  const providers = window.MT.providers;
  const sides = {};
  let folders = [];
  const rows = document.getElementById('folder-rows');
  const box = document.getElementById('folders');
  const hint = document.getElementById('folders-hint');
  const btnLive = document.getElementById('start-live');
  const btnBg = document.getElementById('start-bg');

  // ---------------------------------------------------------------- Seiten (Von / Nach)
  document.querySelectorAll('.mside').forEach(el => {
    const side = el.dataset.side;
    const q = s => el.querySelector(s);
    const s = sides[side] = {
      el, checked: false,
      provider: q('.f-provider'), hint: q('.f-hint'), user: q('.f-user'), pass: q('.f-pass'),
      host: q('.f-host'), port: q('.f-port'), security: q('.f-security'),
      authChoice: q('.f-authchoice'), pwBox: q('.f-pwbox'), oauthBox: q('.f-oauthbox'),
      oauthBtn: q('.f-oauthbtn'), oauthLabel: q('.f-oauthlabel'), oauthStatus: q('.f-oauthstatus'),
      result: q('.f-result'), server: q('.f-server'),
      oauthEmail: window.MT.oauth[side] || null,
    };

    providers.forEach(p => s.provider.add(new Option(p.name, p.id)));

    s.provider.addEventListener('change', () => applyProvider(s));
    el.querySelectorAll('input[type=radio]').forEach(r => r.addEventListener('change', () => updateAuth(s)));
    [s.user, s.pass, s.host, s.port, s.security].forEach(i => i.addEventListener('input', () => invalidate(s)));

    // Anbieter anhand der E-Mail-Domain vorschlagen
    s.user.addEventListener('change', () => {
      const m = s.user.value.trim().toLowerCase().match(/@([^@\s]+)$/);
      if (!m || s.provider.value) return;
      const p = providers.find(p => p.domains.includes(m[1]));
      if (p) { s.provider.value = p.id; applyProvider(s); }
    });

    s.oauthBtn.addEventListener('click', () => {
      const p = currentProvider(s);
      if (!p) return;
      window.open('index.php?r=oauth/start&p=' + encodeURIComponent(p.oauth) + '&side=' + side, 'oauth', 'width=520,height=680');
    });

    q('.f-check').addEventListener('click', () => check(s, side));
    applyProvider(s);
    s.server.open = true;
  });

  window.addEventListener('message', ev => {
    if (ev.origin !== location.origin || !ev.data || ev.data.type !== 'oauth') return;
    const s = sides[ev.data.side];
    if (!s) return;
    if (ev.data.ok) {
      s.oauthEmail = ev.data.email;
      if (!s.user.value) s.user.value = ev.data.email;
      invalidate(s);
    } else {
      alert(ev.data.error);
    }
    updateAuth(s);
  });

  function currentProvider(s) {
    return providers.find(p => String(p.id) === s.provider.value) || null;
  }

  function applyProvider(s) {
    const p = currentProvider(s);
    if (p) {
      s.host.value = p.host; s.port.value = p.port; s.security.value = p.security;
      s.hint.textContent = p.hint || '';
      s.server.open = false;
    } else {
      s.hint.textContent = '';
      s.server.open = true;
    }
    s.authChoice.classList.toggle('hidden', !(p && p.oauth));
    if (p && p.oauth) s.oauthLabel.textContent = 'Mit ' + p.oauth_name + ' anmelden';
    updateAuth(s);
    invalidate(s);
  }

  function authMode(s) {
    const p = currentProvider(s);
    if (!p || !p.oauth) return 'password';
    const r = s.el.querySelector('input[type=radio]:checked');
    return r ? r.value : 'oauth';
  }

  function updateAuth(s) {
    const oauth = authMode(s) === 'oauth';
    s.pwBox.classList.toggle('hidden', oauth);
    s.oauthBox.classList.toggle('hidden', !oauth);
    const p = currentProvider(s);
    s.oauthBtn.textContent = (s.oauthEmail ? 'Erneut anmelden bei ' : 'Anmelden bei ') + (p ? p.oauth_name : '');
    s.oauthStatus.textContent = s.oauthEmail ? '✔ angemeldet als ' + s.oauthEmail : 'noch nicht angemeldet';
  }

  function cred(s) {
    return {
      host: s.host.value.trim(), port: s.port.value, security: s.security.value,
      user: s.user.value.trim(), pass: s.pass.value, auth: authMode(s),
    };
  }

  function invalidate(s) {
    s.checked = false;
    setResult(s.result, true, '');
    s.result.className = 'f-result';
    resetFolders();
  }

  async function check(s, side) {
    setResult(s.result, null, 'Prüfe …');
    const r = await api('check', { side, cred: cred(s) });
    s.checked = !!r.ok;
    setResult(s.result, r.ok, r.ok ? r.message : r.error);
    updateButtons();
  }

  // ---------------------------------------------------------------- Ordner

  function resetFolders() {
    folders = [];
    box.classList.add('hidden');
    hint.textContent = 'Beide Verbindungen prüfen und dann „Ordner laden“ klicken.';
    updateButtons();
  }

  document.getElementById('load-folders').addEventListener('click', async () => {
    hint.textContent = 'Lade Ordner …';
    hint.className = 'muted busy';
    const r = await api('folders', { src: cred(sides.src), dst: cred(sides.dst) });
    if (!r.ok) {
      hint.textContent = r.error;
      hint.className = 'err';
      return;
    }
    sides.src.checked = sides.dst.checked = true;
    hint.textContent = '';
    hint.className = 'muted';
    folders = r.folders;
    renderFolders(r.dst_paths || []);
    updateButtons();
  });

  function renderFolders(dstPaths) {
    let dl = document.getElementById('dst-paths');
    if (!dl) { dl = document.createElement('datalist'); dl.id = 'dst-paths'; document.body.appendChild(dl); }
    dl.innerHTML = dstPaths.map(p => '<option value="' + esc(p) + '">').join('');

    rows.innerHTML = folders.map((f, i) => {
      const leaf = f.path.split('/').pop();
      const badge = f.special ? ' <span class="badge">' + esc(f.special) + '</span>' : '';
      const note = f.note ? '<div class="small muted">' + esc(f.note) + '</div>' : '';
      if (!f.selectable) {
        return '<tr class="disabled"><td></td><td style="padding-left:' + (f.depth * 18 + 6) + 'px">📁 ' + esc(leaf) + '</td><td></td><td class="muted small">(nur Container)</td></tr>';
      }
      return '<tr>' +
        '<td><input type="checkbox" data-i="' + i + '" class="f-sel"' + (f.checked ? ' checked' : '') + '></td>' +
        '<td style="padding-left:' + (f.depth * 18 + 6) + 'px">📁 ' + esc(leaf) + badge + note + '</td>' +
        '<td class="num">' + (f.count ?? '?') + '</td>' +
        '<td><input type="text" class="f-target" data-i="' + i + '" value="' + esc(f.target) + '" list="dst-paths"></td>' +
        '</tr>';
    }).join('');
    box.classList.remove('hidden');
    rows.querySelectorAll('.f-sel').forEach(c => c.addEventListener('change', () => {
      folders[c.dataset.i].checked = c.checked; summary();
    }));
    rows.querySelectorAll('.f-target').forEach(t => t.addEventListener('input', () => { folders[t.dataset.i].target = t.value; }));
    summary();
  }

  function summary() {
    const sel = folders.filter(f => f.selectable && f.checked);
    const n = sel.reduce((a, f) => a + (f.count || 0), 0);
    document.getElementById('folder-sum').textContent = sel.length + ' Ordner mit ' + n.toLocaleString('de-DE') + ' Nachrichten ausgewählt.';
    updateButtons();
  }

  function setAll(v) {
    folders.forEach(f => { if (f.selectable) f.checked = v; });
    rows.querySelectorAll('.f-sel').forEach(c => { c.checked = v; });
    summary();
  }
  document.getElementById('sel-all').addEventListener('click', e => { e.preventDefault(); setAll(true); });
  document.getElementById('sel-none').addEventListener('click', e => { e.preventDefault(); setAll(false); });

  // ---------------------------------------------------------------- Start

  function updateButtons() {
    const ok = folders.some(f => f.selectable && f.checked);
    btnLive.disabled = btnBg.disabled = !ok;
  }

  async function start(mode) {
    const res = document.getElementById('start-result');
    btnLive.disabled = btnBg.disabled = true;
    setResult(res, null, 'Lege Job an …');
    const r = await api('create', {
      src: cred(sides.src), dst: cred(sides.dst),
      folders: folders.filter(f => f.selectable && f.checked).map(f => ({ name: f.name, path: f.path, target: f.target })),
      notify: document.getElementById('notify').value.trim(),
      mode,
    });
    if (!r.ok) {
      setResult(res, false, r.error);
      updateButtons();
      return;
    }
    location.href = 'index.php?r=job&id=' + r.id + (mode === 'live' ? '&live=1' : '');
  }
  btnLive.addEventListener('click', () => start('live'));
  btnBg.addEventListener('click', () => start('background'));
})();
