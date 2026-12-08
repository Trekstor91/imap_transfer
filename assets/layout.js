// Handy: Seitenleiste als Schublade. Öffnen mit #sideOpen, schließen durch Auswahl, Tippen daneben oder Escape.
(() => {
  const btn = document.getElementById('sideOpen');
  const shade = document.getElementById('sideShade');
  const side = document.getElementById('side');
  if (!btn || !side) return;
  function open() {
    document.body.classList.add('side-open');
    btn.setAttribute('aria-expanded', 'true');
    const first = side.querySelector('a');
    if (first) first.focus();
  }
  function close(back) {
    document.body.classList.remove('side-open');
    btn.setAttribute('aria-expanded', 'false');
    if (back) btn.focus();
  }
  btn.addEventListener('click', open);
  shade.addEventListener('click', () => close(true));
  side.addEventListener('click', e => { if (e.target.closest('a')) close(false); });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && document.body.classList.contains('side-open')) close(true);
  });
})();
