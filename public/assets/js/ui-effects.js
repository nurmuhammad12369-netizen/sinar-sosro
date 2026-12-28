/* SINAR SOSRO WMS — efek interaksi (tanpa pustaka, aman CSP, offline):
 *  1) Ripple + animasi tekan pada tombol (animasi tekan kartu/menu ada di CSS).
 *  2) Loading halaman: bar progres di atas + skeleton shimmer pada area isi saat pindah halaman / kirim formulir.
 *  3) Tombol kirim berputar (spinner) selagi formulir diproses.
 * Hormati pengaturan "kurangi gerakan" (prefers-reduced-motion). Pengecualian: tautan unduhan/ekspor/cetak, target baru, hash. */
(function () {
  'use strict';
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var body = document.body, showTimer = null, safetyTimer = null, overlay = null, bar = null;

  /* ---------- 1) ripple ---------- */
  var RIPPLE = '.btn,.tb-quick,.btn-dl,.panel-btn,.tab,.dash-more,.btn-primary';
  document.addEventListener('pointerdown', function (e) {
    if (reduce || e.button > 0) { return; }
    var t = e.target.closest ? e.target.closest(RIPPLE) : null;
    if (!t || t.disabled || t.getAttribute('aria-disabled') === 'true') { return; }
    var r = t.getBoundingClientRect(), d = Math.max(r.width, r.height) * 2, s = document.createElement('span');
    s.className = 'ripple';
    s.style.width = s.style.height = d + 'px';
    s.style.left = (e.clientX - r.left - d / 2) + 'px';
    s.style.top = (e.clientY - r.top - d / 2) + 'px';
    t.appendChild(s);
    setTimeout(function () { if (s.parentNode) { s.parentNode.removeChild(s); } }, 650);
  }, { passive: true });

  /* ---------- 2) loading halaman ---------- */
  function skeletonHtml() {
    var cards = '', i;
    for (i = 0; i < 4; i++) { cards += '<div class="sk sk-card"></div>'; }
    return '<div class="sk sk-title"></div><div class="sk sk-sub"></div><div class="sk-row4">' + cards + '</div>' +
           '<div class="sk-row2"><div class="sk sk-panel"></div><div class="sk sk-panel"></div></div><div class="sk sk-panel sk-wide"></div>';
  }
  function start() {
    if (showTimer || overlay) { return; }
    // Tampil hanya bila pemuatan > 180 ms, supaya halaman cepat tidak berkedip.
    showTimer = setTimeout(function () {
      var content = document.querySelector('.content'); if (!content) { return; }
      bar = document.createElement('div'); bar.className = 'nav-progress'; bar.setAttribute('aria-hidden', 'true'); body.appendChild(bar);
      overlay = document.createElement('div'); overlay.className = 'nav-skeleton'; overlay.setAttribute('aria-hidden', 'true'); overlay.innerHTML = skeletonHtml();
      content.insertBefore(overlay, content.firstChild);
      body.classList.add('nav-loading'); content.setAttribute('aria-busy', 'true');
    }, 180);
    safetyTimer = setTimeout(stop, 15000);   // unduhan tidak memindahkan halaman: jangan biarkan skeleton menggantung
  }
  function stop() {
    clearTimeout(showTimer); clearTimeout(safetyTimer); showTimer = safetyTimer = null;
    if (overlay && overlay.parentNode) { overlay.parentNode.removeChild(overlay); }
    if (bar && bar.parentNode) { bar.parentNode.removeChild(bar); }
    overlay = bar = null; body.classList.remove('nav-loading');
    var c = document.querySelector('.content'); if (c) { c.removeAttribute('aria-busy'); }
    Array.prototype.forEach.call(document.querySelectorAll('.is-loading'), function (b) { b.classList.remove('is-loading'); });
  }
  function skipUrl(href) {
    return /(^|\/)(export|download|print|logout)\b|[?&](download|template|print)=/i.test(href);
  }
  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
    var a = e.target.closest ? e.target.closest('a[href]') : null;
    if (a) {
      var h = a.getAttribute('href') || '';
      if ((a.target && a.target !== '_self') || a.hasAttribute('download') || a.hasAttribute('data-no-loading') || a.hasAttribute('data-download') ||
          h.charAt(0) === '#' || /^(javascript|mailto|tel):/i.test(h) || a.origin !== window.location.origin || skipUrl(a.href)) { return; }
      if (a.pathname === window.location.pathname && a.search === window.location.search && a.hash) { return; }
      return start();
    }
    if (e.target.closest && e.target.closest('#confirmYes')) { start(); }   // lanjut setelah dialog konfirmasi
  });
  document.addEventListener('submit', function (e) {
    if (e.defaultPrevented) { return; }
    var f = e.target;
    if (!f || f.hasAttribute('data-no-loading') || (f.target && f.target !== '_self') || skipUrl(f.action || '')) { return; }
    var btn = e.submitter || f.querySelector('button[type=submit],button:not([type])');
    if (btn && !btn.hasAttribute('data-no-loading')) { btn.classList.add('is-loading'); }
    start();
  });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { stop(); } });   // tombol Back (cache browser)
})();
